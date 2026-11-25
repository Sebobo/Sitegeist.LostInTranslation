<?php
declare(strict_types=1);

namespace Sitegeist\LostInTranslation\Tests\Unit\ContentRepository;

use Neos\ContentRepository\Domain\Model\NodeInterface;
use Neos\ContentRepository\Domain\Model\NodeType;
use Neos\ContentRepository\Domain\Model\Workspace;
use Neos\ContentRepository\Domain\Service\Context;
use Neos\Flow\Tests\UnitTestCase;
use Sitegeist\LostInTranslation\ContentRepository\NodeTranslationService;

class NodeTranslationServiceTest extends UnitTestCase
{
    private function createService(): NodeTranslationService
    {
        $service = new NodeTranslationService();
        $this->inject($service, 'enabled', true);
        $this->inject($service, 'excludedNodePaths', []);
        $this->inject($service, 'languageDimensionName', 'language');
        $this->inject($service, 'contentDimensionConfiguration', [
            'language' => [
                'default' => 'de_DE',
                'defaultPreset' => 'de_DE',
                'presets' => [
                    'de_DE' => ['label' => 'Deutsch', 'values' => ['de_DE']],
                    'en_GB' => [
                        'label' => 'English (UK)',
                        'values' => ['en_GB', 'de_DE'],
                        'options' => ['translationStrategy' => NodeTranslationService::TRANSLATION_STRATEGY_SYNC],
                    ],
                ],
            ],
        ]);

        return $service;
    }

    private function createContext(?NodeInterface $siteNode): Context
    {
        $context = $this->createMock(Context::class);
        $context->method('getTargetDimensions')->willReturn(['language' => 'de_DE']);
        $context->method('getNode')->willReturn($siteNode);

        return $context;
    }

    private function createSiteNode(?bool $automaticTranslation): NodeInterface
    {
        $siteNode = $this->createMock(NodeInterface::class);
        $siteNode->method('getPath')->willReturn('/sites/example');
        $siteNode->method('getProperty')
            ->with(NodeTranslationService::PROPERTY_SITE_AUTOMATIC_TRANSLATION)
            ->willReturn($automaticTranslation);

        return $siteNode;
    }

    private function createNode(Context $context, string $path = '/sites/example/page'): NodeInterface
    {
        $node = $this->createMock(NodeInterface::class);
        $node->method('getPath')->willReturn($path);
        $node->method('getIdentifier')->willReturn('node-identifier');
        $node->method('getNodeType')->willReturn(new NodeType('Example', [], []));
        $node->method('getContext')->willReturn($context);

        return $node;
    }

    private function collectNodes(NodeTranslationService $service, NodeInterface $node): array
    {
        $workspace = $this->createMock(Workspace::class);
        $workspace->method('getName')->willReturn('live');

        $service->collectNodesToBeTranslated($node, $workspace);

        return (function (): array {
            return $this->nodesToBeTranslated;
        })->call($service);
    }

    public function testSwitchedOffSiteIsNotTranslated(): void
    {
        $service = $this->createService();
        $node = $this->createNode($this->createContext($this->createSiteNode(false)));

        self::assertFalse($service->isSiteTranslationEnabled($node));
    }

    public function testSwitchedOnSiteIsTranslated(): void
    {
        $service = $this->createService();
        $node = $this->createNode($this->createContext($this->createSiteNode(true)));

        self::assertTrue($service->isSiteTranslationEnabled($node));
    }

    public function testSiteWithoutTheSwitchStaysTranslated(): void
    {
        $service = $this->createService();
        $node = $this->createNode($this->createContext($this->createSiteNode(null)));

        self::assertTrue($service->isSiteTranslationEnabled($node));
    }

    public function testUnreadableSiteNodeStaysTranslated(): void
    {
        $service = $this->createService();
        $node = $this->createNode($this->createContext(null));

        self::assertTrue($service->isSiteTranslationEnabled($node));
    }

    public function testNodeOutsideASiteStaysTranslated(): void
    {
        $service = $this->createService();
        $context = $this->createMock(Context::class);
        $context->expects(self::never())->method('getNode');
        $node = $this->createNode($context, '/sites');

        self::assertTrue($service->isSiteTranslationEnabled($node));
    }

    public function testSiteSwitchIsReadOncePerSite(): void
    {
        $service = $this->createService();
        $siteNode = $this->createMock(NodeInterface::class);
        $siteNode->expects(self::once())
            ->method('getProperty')
            ->with(NodeTranslationService::PROPERTY_SITE_AUTOMATIC_TRANSLATION)
            ->willReturn(false);
        $node = $this->createNode($this->createContext($siteNode));

        self::assertFalse($service->isSiteTranslationEnabled($node));
        self::assertFalse($service->isSiteTranslationEnabled($node));
    }

    public function testNodeOfASwitchedOffSiteIsNotCollectedForTranslation(): void
    {
        $service = $this->createService();
        $node = $this->createNode($this->createContext($this->createSiteNode(false)));

        self::assertSame([], $this->collectNodes($service, $node));
    }

    public function testNodeOfASwitchedOnSiteIsCollectedForTranslation(): void
    {
        $service = $this->createService();
        $node = $this->createNode($this->createContext($this->createSiteNode(true)));

        self::assertCount(1, $this->collectNodes($service, $node));
    }
}
