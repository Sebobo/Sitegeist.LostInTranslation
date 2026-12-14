<?php

declare(strict_types=1);

namespace Sitegeist\LostInTranslation\ContentRepository;

use Neos\ContentRepository\Domain\Model\NodeInterface;
use Neos\ContentRepository\Domain\Model\Workspace;
use Neos\ContentRepository\Domain\Service\Context;
use Neos\ContentRepository\Domain\Service\ContextFactoryInterface;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Persistence\Doctrine\PersistenceManager;
use Neos\Flow\Persistence\Exception\IllegalObjectTypeException;
use Neos\Neos\Service\PublishingService;
use Neos\Neos\Utility\NodeUriPathSegmentGenerator;
use Psr\Log\LoggerInterface;
use Sitegeist\LostInTranslation\Domain\TranslatableProperty\TranslatablePropertyNamesFactory;
use Sitegeist\LostInTranslation\Domain\TranslationServiceInterface;
use Sitegeist\LostInTranslation\Utility\ArrayFlatteningUtility;

/**
 * @Flow\Scope("singleton")
 */
class NodeTranslationService
{
    public const TRANSLATION_STRATEGY_ONCE = 'once';
    public const TRANSLATION_STRATEGY_SYNC = 'sync';
    public const TRANSLATION_STRATEGY_NONE = 'none';

    /**
     * Name of the node property that excludes a single node from the automatic
     * translation of its text properties.
     *
     * @see Configuration/NodeTypes.yaml
     */
    public const PROPERTY_DISABLE_AUTOMATIC_TRANSLATION = 'disableAutomaticTranslation';

    /**
     * Name of the node property on the site node that switches the automatic
     * translation for the whole site.
     *
     * @see Configuration/NodeTypes.yaml
     */
    public const PROPERTY_SITE_AUTOMATIC_TRANSLATION = 'automaticTranslation';

    /**
     * @Flow\Inject
     * @var TranslationServiceInterface
     */
    protected $translationService;

    /**
     * @Flow\Inject
     * @var PublishingService
     */
    protected $publishingService;

    /**
     * @Flow\InjectConfiguration(path="nodeTranslation.enabled")
     * @var bool
     */
    protected $enabled;

    /**
     * @Flow\InjectConfiguration(path="nodeTranslation.translateInlineEditables")
     * @var bool
     */
    protected $translateRichtextProperties;

    /**
     * @Flow\InjectConfiguration(path="nodeTranslation.languageDimensionName")
     * @var string
     */
    protected $languageDimensionName;

    /**
     * @Flow\InjectConfiguration(path="nodeTranslation.skipAuthorizationChecks")
     * @var bool
     */
    protected $skipAuthorizationChecks;

    /**
     * @Flow\InjectConfiguration(path="nodeTranslation.excludedNodePaths")
     * @var array<string>
     */
    protected $excludedNodePaths = [];

    /**
     * @Flow\InjectConfiguration(package="Neos.ContentRepository", path="contentDimensions")
     * @var array<string,array{'default': string, 'defaultPreset': string, 'presets': array<string,mixed> }>
     */
    protected $contentDimensionConfiguration;

    /**
     * @var Context[]
     */
    protected $contextFirstLevelCache = [];

    /**
     * @Flow\Inject
     * @var ContextFactoryInterface
     */
    protected $contextFactory;

    /**
     * @Flow\Inject
     * @var \Neos\Flow\Security\Context
     */
    protected $securityContext;

    /**
     * @Flow\Inject
     * @var NodeUriPathSegmentGenerator
     */
    protected $nodeUriPathSegmentGenerator;

    /**
     * @Flow\Inject
     * @var TranslatablePropertyNamesFactory
     */
    protected $translatablePropertiesFactory;

    /**
     * @Flow\InjectConfiguration(path="nodeTranslation.experimental-applyHtmlEntityDecodeAfterTranslation")
     * @var bool
     */
    protected $experimentalApplyHtmlEntityDecodeAfterTranslation = false;

    #[Flow\Inject('Sitegeist.LostInTranslation:TranslationLogger', false)]
    protected LoggerInterface $logger;

    /**
     * This is an internal property and should always be 'live'.
     * Its only purpose is to be overridden in functional testing.
     *
     * @var string
     */
    protected $liveWorkspaceName = 'live';

    /**
     * @Flow\Inject
     * @var PersistenceManager
     */
    protected $persistenceManager;

    /**
     * If nodes are moved in Neos, then it will move node variants in other dimensions
     * as well. As we already move nodes when we sync, we don't want this behaviour
     * twice. With this property and the respective aspect, we prevent that.
     *
     * @var bool
     */
    protected bool $recursionPreventionEnabled = true;

    /**
     * @var array<string, array<string, array<string, NodeInterface>>>
     */
    protected array $nodesToBeTranslated = [];

    /**
     * Whether the automatic translation is switched on for the site of a node,
     * indexed by the path of the site node. The publish signal runs per node, so
     * the switch is read from the site node once per site and request.
     *
     * @var array<string, bool>
     */
    protected array $siteTranslationEnabled = [];

    /**
     * @param NodeInterface $node
     * @param Context $context
     * @param bool $recursive
     * @return void
     */
    public function afterAdoptNode(NodeInterface $node, Context $context, bool $recursive): void
    {
        if (!$this->enabled) {
            return;
        }

        if (!empty($this->excludedNodePaths)) {
            foreach ($this->excludedNodePaths as $excludedNodePath) {
                if (str_starts_with($node->getPath(), $excludedNodePath)) {
                    return;
                }
            }
        }

        if (!$this->isSiteTranslationEnabled($node)) {
            return;
        }

        $isAutomaticTranslationEnabledForNodeType = $node->getNodeType()->getConfiguration(
            'options.automaticTranslation'
        ) ?? true;
        if (!$isAutomaticTranslationEnabledForNodeType) {
            return;
        }

        $targetDimensionValue = $context->getTargetDimensions()[$this->languageDimensionName];
        $languagePreset = $this->contentDimensionConfiguration[$this->languageDimensionName]['presets'][$targetDimensionValue];
        $translationStrategy = $languagePreset['options']['translationStrategy'] ?? self::TRANSLATION_STRATEGY_ONCE;
        if ($translationStrategy !== self::TRANSLATION_STRATEGY_ONCE) {
            return;
        }

        $this->recursionPreventionEnabled = false;
        try {
            $adoptedNode = $context->getNodeByIdentifier((string)$node->getIdentifier());
            if ($adoptedNode instanceof NodeInterface) {
                $this->translateNode($node, $adoptedNode, $context);
            }
        } finally {
            $this->recursionPreventionEnabled = true;
        }
    }

    /**
     * @param NodeInterface $node
     * @param Workspace $workspace
     * @return void
     */
    public function collectNodesToBeTranslated(NodeInterface $node, Workspace $workspace): void
    {
        if (!$this->enabled) {
            return;
        }

        if ($workspace->getName() !== $this->liveWorkspaceName) {
            return;
        }

        if (!empty($this->excludedNodePaths)) {
            foreach ($this->excludedNodePaths as $excludedNodePath) {
                if (str_starts_with($node->getPath(), $excludedNodePath)) {
                    return;
                }
            }
        }

        if (!$this->isSiteTranslationEnabled($node)) {
            return;
        }

        $isAutomaticTranslationEnabledForNodeType = $node->getNodeType()->getConfiguration(
            'options.automaticTranslation'
        ) ?? true;
        if (!$isAutomaticTranslationEnabledForNodeType) {
            return;
        }

        $nodeSourceDimensionValue = $node->getContext()->getTargetDimensions()[$this->languageDimensionName];
        $defaultPreset = $this->contentDimensionConfiguration[$this->languageDimensionName]['defaultPreset'];

        if ($nodeSourceDimensionValue !== $defaultPreset) {
            return;
        }

        $this->nodesToBeTranslated[$workspace->getName()][$nodeSourceDimensionValue][$node->getIdentifier()] = $node;
    }

    /**
     * Reads the site switch off the site node of the given node.
     *
     * The site node is resolved by path in the context of the node and not with
     * ContentContext::getCurrentSiteNode(), because the contexts created for the
     * translation commands have no current site. A node outside a site, a site
     * node that cannot be read and a site type without the property all leave the
     * translation enabled.
     */
    public function isSiteTranslationEnabled(NodeInterface $node): bool
    {
        if (!preg_match('#^(/sites/[^/]+)#', $node->getPath(), $matches)) {
            return true;
        }

        $sitePath = $matches[1];
        if (!array_key_exists($sitePath, $this->siteTranslationEnabled)) {
            $siteNode = $node->getPath() === $sitePath
                ? $node
                : $node->getContext()->getNode($sitePath);
            $this->siteTranslationEnabled[$sitePath] = !$siteNode instanceof NodeInterface
                || $siteNode->getProperty(self::PROPERTY_SITE_AUTOMATIC_TRANSLATION) !== false;
        }

        return $this->siteTranslationEnabled[$sitePath];
    }

    /**
     * @return void
     * @throws IllegalObjectTypeException|\Exception
     */
    public function translateNodes(): void
    {
        // The nodes are taken out of the collection before they are translated: the publishing
        // of a translated node writes to the database, and the signal that starts the
        // translation is sent again - the nodes would be translated a second time.
        $nodesToBeTranslated = $this->nodesToBeTranslated;
        $this->nodesToBeTranslated = [];

        /**
         * @var string $workspaceName
         * @var array<string, array<string, NodeInterface>> $nodesByWorkspace
         */
        foreach ($nodesToBeTranslated as $workspaceName => $nodesByWorkspace) {
            /**
             * @var array<string, NodeInterface> $nodesByLanguageDimensionValue
             */
            foreach ($nodesByWorkspace as $nodesByLanguageDimensionValue) {
                foreach ($nodesByLanguageDimensionValue as $node) {
                    if ($this->skipAuthorizationChecks) {
                        $this->securityContext->withoutAuthorizationChecks(function () use ($node, $workspaceName) {
                            $this->syncNode($node, $workspaceName);
                        });
                    } else {
                        $this->syncNode($node, $workspaceName);
                    }
                }
            }
        }

        $this->persistenceManager->persistAll();
    }

    /**
     * All translatable properties from the source node are collected and passed translated via deepl and
     * applied to the target node
     *
     * @param NodeInterface $sourceNode
     * @param NodeInterface $targetNode
     * @param Context $context
     * @return void
     */
    public function translateNode(NodeInterface $sourceNode, NodeInterface $targetNode, Context $context): void
    {
        if (!$this->isSiteTranslationEnabled($sourceNode)) {
            $this->logger->debug(
                sprintf(
                    'translateNode: skipping node "%s", "%s" is off for its site',
                    $sourceNode->getIdentifier(),
                    self::PROPERTY_SITE_AUTOMATIC_TRANSLATION,
                )
            );

            return;
        }

        $translatableProperties = $this->translatablePropertiesFactory->createForNodeType($sourceNode->getNodeType());

        $sourceDimensionValue = $sourceNode->getContext()->getTargetDimensions()[$this->languageDimensionName];
        $targetDimensionValue = $context->getTargetDimensions()[$this->languageDimensionName];

        $sourceLanguage = explode('_', $sourceDimensionValue)[0];
        $targetLanguage = explode('_', $targetDimensionValue)[0];

        $sourceLanguagePreset = $this->contentDimensionConfiguration[$this->languageDimensionName]['presets'][$sourceDimensionValue];
        $targetLanguagePreset = $this->contentDimensionConfiguration[$this->languageDimensionName]['presets'][$targetDimensionValue];

        if (array_key_exists('options', $sourceLanguagePreset) && array_key_exists(
                'deeplLanguage',
                $sourceLanguagePreset['options']
            )) {
            $sourceLanguage = $sourceLanguagePreset['options']['deeplLanguage'];
            if (str_contains($sourceLanguage, ':')) {
                $sourceLanguageParts = explode(':', $sourceLanguage, 2);
                $sourceLanguage = $sourceLanguageParts[0];
            }
        }

        if (array_key_exists('options', $targetLanguagePreset) && array_key_exists(
                'deeplLanguage',
                $targetLanguagePreset['options']
            )) {
            $targetLanguage = $targetLanguagePreset['options']['deeplLanguage'];
            if (str_contains($targetLanguage, ':')) {
                $targetLanguageParts = explode(':', $targetLanguage, 2);
                $targetLanguage = $targetLanguageParts[1];
            }
        }
        if (empty($sourceLanguage) || empty($targetLanguage) || ($sourceLanguage == $targetLanguage)) {
            $this->logger->debug(
                sprintf(
                    'translateNode: skipping node "%s", source="%s" target="%s"',
                    $sourceNode->getIdentifier(),
                    $sourceLanguage,
                    $targetLanguage,
                )
            );
            return;
        }

        $this->logger->debug(
            sprintf(
                'translateNode: node "%s" source="%s" target="%s"',
                $sourceNode->getIdentifier(),
                $sourceLanguage,
                $targetLanguage,
            )
        );

        // The "true" here is necessary to receive referenced nodes just as identifiers and not as objects!
        /** @phpstan-ignore arguments.count */
        $properties = (array)$sourceNode->getProperties(true);
        $propertiesToTranslate = [];

        $automaticTranslationIsDisabled = $sourceNode->getProperty(self::PROPERTY_DISABLE_AUTOMATIC_TRANSLATION) === true;
        if ($automaticTranslationIsDisabled) {
            $this->logger->debug(
                sprintf(
                    'translateNode: skipping automatic translation of node "%s" for preset "%s", "%s" is set',
                    $sourceNode->getIdentifier(),
                    $targetLanguage,
                    self::PROPERTY_DISABLE_AUTOMATIC_TRANSLATION,
                )
            );
        }

        foreach ($properties as $propertyName => $propertyValue) {
            if ($automaticTranslationIsDisabled && $translatableProperties->isTranslatable($propertyName)) {
                // The translation of this node is maintained by hand, so its text is neither
                // sent to deepl nor copied over from the source. Removing it from $properties
                // keeps it out of the properties applied to the target node further down.
                unset($properties[$propertyName]);
                continue;
            }
            if (empty($propertyValue)) {
                $this->logger->debug(
                    sprintf(
                        'translateNode: empty source for property "%s" on node "%s"',
                        $propertyName,
                        $sourceNode->getIdentifier(),
                    )
                );
                continue;
            }
            assert($propertyName !== '');
            assert($propertyValue !== '');
            if (!$translatableProperties->isTranslatable($propertyName)) {
                continue;
            }
            if (is_string($propertyValue) && trim(strip_tags($propertyValue)) === "") {
                $this->logger->debug(
                    sprintf(
                        'translateNode: property "%s" on node "%s" contains no text after stripping tags',
                        $propertyName,
                        $sourceNode->getIdentifier(),
                    )
                );
                continue;
            }
            if ($connector = $translatableProperties->getTranslationObjectConnector($propertyName)) {
                $propertiesToTranslate[$propertyName] = $connector->extractTranslations($propertyValue);
                unset($properties[$propertyName]);
            } else {
                $propertiesToTranslate[$propertyName] = $propertyValue;
                unset($properties[$propertyName]);
            }
        }

        if (count($propertiesToTranslate) > 0) {
            $this->logger->debug(
                sprintf(
                    'translateNode: translating %d properties for node "%s"',
                    count($propertiesToTranslate),
                    $sourceNode->getIdentifier(),
                )
            );
            $propertiesToTranslateDeflated = ArrayFlatteningUtility::deflate($propertiesToTranslate);
            /** @var array<non-empty-string, string> $translatedPropertiesDeflated */
            $translatedPropertiesDeflated = $this->translationService->translate(
                $propertiesToTranslateDeflated,
                $targetLanguage,
                $sourceLanguage
            );
            if ($this->experimentalApplyHtmlEntityDecodeAfterTranslation) {
                $translatedPropertiesDeflated = array_map(
                    static fn(string $value): string => html_entity_decode($value),
                    $translatedPropertiesDeflated,
                );
            }
            $translatedProperties = ArrayFlatteningUtility::enflate($translatedPropertiesDeflated);
            $properties = array_merge($translatedProperties, $properties);
        } else {
            $this->logger->debug(
                sprintf(
                    'translateNode: %s for node "%s"',
                    $automaticTranslationIsDisabled
                        ? 'automatic translation disabled, only non-translatable properties are synchronized'
                        : 'no translatable properties with values',
                    $sourceNode->getIdentifier(),
                )
            );
            $translatedProperties = [];
        }

        $propertiesSet = 0;
        foreach ($properties as $propertyName => $propertyValue) {
            // Make sure the uriPathSegment is valid
            if ($propertyName === 'uriPathSegment' && !preg_match('/^[a-z0-9\-]+$/i', $propertyValue)) {
                $propertyValue = $this->nodeUriPathSegmentGenerator->generateUriPathSegment(null, $propertyValue);
            }
            if (is_array($propertyValue)) {
                $targetValue = $sourceNode->getProperty($propertyName);
                if ($connector = $translatableProperties->getTranslationObjectConnector($propertyName)) {
                    if (is_object($targetValue)) {
                        $targetValue = $connector->applyTranslations($targetValue, $propertyValue);
                    }
                }
            } else {
                $targetValue = $propertyValue;
            }
            if ($targetNode->getProperty($propertyName) !== $targetValue) {
                $targetNode->setProperty($propertyName, $targetValue);
                $propertiesSet++;
            }
        }

        $this->logger->debug(
            sprintf(
                'translateNode: updated %d properties on node "%s"',
                $propertiesSet,
                $targetNode->getIdentifier(),
            )
        );
    }

    /**
     * @param string $language
     * @param string $workspaceName
     * @return Context
     */
    public function getContextForLanguageDimensionAndWorkspaceName(
        string $language,
        string $workspaceName = 'live'
    ): Context {
        $dimensionAndWorkspaceIdentifierHash = md5(trim($language . $workspaceName));

        if (array_key_exists($dimensionAndWorkspaceIdentifierHash, $this->contextFirstLevelCache)) {
            return $this->contextFirstLevelCache[$dimensionAndWorkspaceIdentifierHash];
        }

        return $this->contextFirstLevelCache[$dimensionAndWorkspaceIdentifierHash] = $this->contextFactory->create(
            array(
                'workspaceName' => $workspaceName,
                'invisibleContentShown' => true,
                'removedContentShown' => true,
                'inaccessibleContentShown' => true,
                'dimensions' => array(
                    $this->languageDimensionName => array($language),
                ),
                'targetDimensions' => array(
                    $this->languageDimensionName => $language,
                ),
            )
        );
    }

    /**
     * Checks the requirements if a node can be synchronised and executes the sync.
     *
     * @param NodeInterface $sourceNode
     * @param string $workspaceName
     * @param string|null $targetPresetIdentifier Restrict syncing to only one language preset
     * @param bool $force Omits checking the translation strategy
     * @return void
     */
    public function syncNode(
        NodeInterface $sourceNode,
        string $workspaceName = 'live',
        ?string $targetPresetIdentifier = null,
        bool $force = false
    ): void {
        $this->logger->debug(
            sprintf(
                'syncNode: node="%s" workspace="%s" targetPreset="%s" force="%s"',
                $sourceNode->getIdentifier(),
                $workspaceName,
                $targetPresetIdentifier ?? 'all',
                $force ? 'yes' : 'no',
            )
        );

        $isAutomaticTranslationEnabledForNodeType = $sourceNode->getNodeType()->getConfiguration(
            'options.automaticTranslation'
        ) ?? true;
        if (!$isAutomaticTranslationEnabledForNodeType) {
            $this->logger->debug(
                sprintf(
                    'syncNode: automatic translation disabled for nodeType "%s" on node "%s"',
                    $sourceNode->getNodeType()->getName(),
                    $sourceNode->getIdentifier(),
                )
            );
            return;
        }

        $nodeSourceDimensionValue = $sourceNode->getContext()->getTargetDimensions()[$this->languageDimensionName];
        $defaultPreset = $this->contentDimensionConfiguration[$this->languageDimensionName]['defaultPreset'];

        if ($nodeSourceDimensionValue !== $defaultPreset) {
            $this->logger->debug(
                sprintf(
                    'syncNode: node "%s" is not in default preset "%s" (is "%s"), skipping',
                    $sourceNode->getIdentifier(),
                    $defaultPreset,
                    $nodeSourceDimensionValue,
                )
            );
            return;
        }

        $this->recursionPreventionEnabled = false;
        foreach ($this->contentDimensionConfiguration[$this->languageDimensionName]['presets'] as $presetIdentifier => $languagePreset) {
            if ($nodeSourceDimensionValue === $presetIdentifier) {
                continue;
            }

            if ($targetPresetIdentifier && $targetPresetIdentifier !== $presetIdentifier) {
                continue;
            }

            $translationStrategy = $languagePreset['options']['translationStrategy'] ?? null;
            if ($translationStrategy !== self::TRANSLATION_STRATEGY_SYNC && !$force) {
                continue;
            }
            if (!$sourceNode->isRemoved()) {
                $this->logger->debug(
                    sprintf(
                        'syncNode: syncing node "%s" into preset "%s"',
                        $sourceNode->getIdentifier(),
                        $presetIdentifier,
                    )
                );
                $context = $this->getContextForLanguageDimensionAndWorkspaceName($presetIdentifier, $workspaceName);
                $context->getFirstLevelNodeCache()->flush();

                $targetNode = $context->adoptNode($sourceNode);

                // Move node if targetNode has no parent or node parents are not matching
                if (!$targetNode->getParent() || ($sourceNode->getParentPath() !== $targetNode->getParentPath())) {
                    $referenceNode = $context->getNodeByIdentifier($sourceNode->getParent()->getIdentifier());
                    if ($referenceNode instanceof NodeInterface) {
                        $targetNode->moveInto($referenceNode);
                    }
                }

                // Sync internal properties
                $targetNode->setNodeType($sourceNode->getNodeType());
                $targetNode->setHidden($sourceNode->isHidden());
                $targetNode->setHiddenInIndex($sourceNode->isHiddenInIndex());
                $targetNode->setHiddenBeforeDateTime($sourceNode->getHiddenBeforeDateTime());
                $targetNode->setHiddenAfterDateTime($sourceNode->getHiddenAfterDateTime());
                $targetNode->setIndex($sourceNode->getIndex());

                $this->translateNode($sourceNode, $targetNode, $context);

                $context->getFirstLevelNodeCache()->flush();
                $this->publishingService->publishNode($targetNode);
                $this->logger->debug(
                    sprintf(
                        'syncNode: published node "%s" in preset "%s"',
                        $sourceNode->getIdentifier(),
                        $presetIdentifier,
                    )
                );
            } else {
                $this->logger->debug(
                    sprintf(
                        'syncNode: source node "%s" is removed, removing variant in preset "%s"',
                        $sourceNode->getIdentifier(),
                        $presetIdentifier,
                    )
                );
                $removeContext = $this->getContextForLanguageDimensionAndWorkspaceName(
                    $presetIdentifier,
                    $workspaceName
                );
                $targetNode = $removeContext->getNodeByIdentifier($sourceNode->getIdentifier());
                if ($targetNode !== null) {
                    $targetNode->setRemoved(true);
                }
            }
        }

        $this->recursionPreventionEnabled = true;
    }

    /**
     * @return bool
     */
    public function isRecursionPreventionEnabled(): bool
    {
        return $this->recursionPreventionEnabled;
    }

    public function resetContextCache(): void
    {
        $this->contextFirstLevelCache = [];
    }
}
