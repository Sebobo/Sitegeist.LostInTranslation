<?php

declare(strict_types=1);

namespace Sitegeist\LostInTranslation\Infrastructure\DeepL;

use DeepL\DeepLException;
use DeepL\TextResult;
use DeepL\TranslateTextOptions;
use Neos\Flow\Annotations as Flow;
use Psr\Log\LoggerInterface;
use Sitegeist\LostInTranslation\Domain\ApiStatus;
use Sitegeist\LostInTranslation\Domain\TranslationServiceInterface;
use Sitegeist\LostInTranslation\Utility\IgnoredTermsUtility;

/**
 * @Flow\Scope("singleton")
 */
class DeepLTranslationService implements TranslationServiceInterface
{
    /**
     * @var array{defaultOptions?: array<string,mixed>, ignoredTerms?:array<string,string>}
     */
    protected array $settings = [];

    #[Flow\Inject('Sitegeist.LostInTranslation:TranslationLogger', false)]
    protected LoggerInterface $logger;

    protected ?DeepLCacheService $translationCache = null;
    protected ?DeepLGlossaryService $glossaryService = null;

    public function __construct(
        private readonly DeeplClientFactory $deeplClientFactory,
        private readonly DeepLAuthenticationKeyFactory $deeplAuthenticationKeyFactory,
    ) {
    }

    public function injectTranslationCache(DeepLCacheService $translationCache): void
    {
        $this->translationCache = $translationCache;
    }

    public function injectDeepLGlossaryService(DeepLGlossaryService $glossaryService): void
    {
        $this->glossaryService = $glossaryService;
    }

    /**
     * @param array{DeepLApi: array{defaultOptions?: array<string,mixed>, ignoredTerms?:array<string,string>}} $settings
     * @return void
     */
    public function injectSettings(array $settings): void
    {
        $this->settings = $settings['DeepLApi'];
    }

    /**
     * @param array<string,string> $texts
     * @param string $targetLanguage
     * @param string|null $sourceLanguage
     * @param bool $useCache Whether the cached translations may be used. A translation that is
     *                      fetched from the API is stored in the cache either way, so the cache
     *                      does not keep a translation that is known to be outdated.
     * @return array<string,string>
     */
    public function translate(array $texts, string $targetLanguage, ?string $sourceLanguage = null, bool $useCache = true): array
    {
        $this->logger->debug(
            sprintf(
                'DeepL translate: %d texts, source="%s" target="%s"',
                count($texts),
                $sourceLanguage ?? 'null',
                $targetLanguage,
            )
        );

        // deepl api does throw critical errors when 'en' or 'pt' is used
        // this prevents that by defaulting to the most likely option
        if (strtolower($targetLanguage) === 'en') {
            $targetLanguage = 'en-GB';
        }
        if (strtolower($targetLanguage) === 'pt') {
            $targetLanguage = 'pt-PT';
        }

        if (
            array_key_exists('defaultOptions', $this->settings)
            && is_array($this->settings['defaultOptions'])
        ) {
            $translateTextOptions = $this->settings['defaultOptions'];
        } else {
            $translateTextOptions = [];
        }

        if ($sourceLanguage) {
            $glossaryId = $this->glossaryService?->findGlossaryId($sourceLanguage, $targetLanguage);
            if ($glossaryId) {
                $this->logger->debug(
                    sprintf(
                        'DeepL translate: using glossary "%s"',
                        $glossaryId,
                    )
                );
                $translateTextOptions[TranslateTextOptions::GLOSSARY] = $glossaryId;
            }
        }

        $cachedEntries = [];

        if ($this->translationCache?->isEnabled()) {
            if ($useCache) {
                foreach ($texts as $i => $text) {
                    if ($cachedValue = $this->translationCache->get($text, $sourceLanguage, $targetLanguage)) {
                        $cachedEntries[$i] = $cachedValue;
                        unset($texts[$i]);
                    }
                }
                $this->logger->debug(
                    sprintf(
                        'DeepL translate: %d cache hits, %d uncached',
                        count($cachedEntries),
                        count($texts),
                    )
                );
                if (empty($texts)) {
                    return $cachedEntries;
                }
            } else {
                $this->logger->debug(
                    sprintf(
                        'DeepL translate: cache skipped, %d texts are translated anew',
                        count($texts),
                    )
                );
            }
        }

        $client = $this->deeplClientFactory->createDeepLClient();

        // store keys and values separately for later reunion
        $keys = array_keys($texts);
        $values = array_values($texts);

        // wrap ignoredTerms
        if (isset($this->settings['ignoredTerms']) && count($this->settings['ignoredTerms']) > 0) {
            $valuesWithMaskedTerms = array_map(
                fn(string $text) => IgnoredTermsUtility::wrapIgnoredTerms($text, $this->settings['ignoredTerms']),
                $values
            );
        } else {
            $valuesWithMaskedTerms = $values;
        }

        try {
            /**
             * @var TextResult[]|TextResult $results
             */
            $results = $client->translateText(
                $valuesWithMaskedTerms,
                $sourceLanguage,
                $targetLanguage,
                $translateTextOptions
            );

            if ($results instanceof TextResult) {
                $results = [$results];
            }

            $translations = array_map(
                fn(TextResult $textResult) => IgnoredTermsUtility::unwrapIgnoredTerms($textResult->text),
                $results
            );

            $translationWithOriginalIndex = array_combine($keys, $translations);

            if ($this->translationCache?->isEnabled()) {
                foreach ($translationWithOriginalIndex as $i => $translatedString) {
                    $originalString = $texts[$i];
                    $this->translationCache->set($originalString, $translatedString, $sourceLanguage, $targetLanguage);
                }
            }

            $mergedTranslatedStrings = array_replace($translationWithOriginalIndex, $cachedEntries);
            ksort($mergedTranslatedStrings);
            return $mergedTranslatedStrings;
        } catch (DeepLException $e) {
            $this->logger->critical(
                sprintf(
                    'DeepL API exception: "%s"',
                    $e->getMessage(),
                )
            );
            $this->logger->critical(
                sprintf(
                    'DeepL API exception: dumping %d text(s) sent to DeepL for source="%s" target="%s":',
                    count($valuesWithMaskedTerms),
                    $sourceLanguage ?? 'null',
                    $targetLanguage,
                )
            );
            foreach ($valuesWithMaskedTerms as $index => $text) {
                $this->logger->critical(
                    sprintf(
                        'DeepL API exception: text[%s] (length %d): %s',
                        $keys[$index] ?? $index,
                        strlen($text),
                        $text,
                    )
                );
            }
            return array_replace($texts, $cachedEntries);
        }
    }

    public function getStatus(): ApiStatus
    {
        try {
            $key = $this->deeplAuthenticationKeyFactory->createDeepLAuthenticationKey();
        } catch (\Exception) {
            return new ApiStatus(false, 0, 0, false, false, false);
        }

        try {
            $client = $this->deeplClientFactory->createDeepLClient();
            $usage = $client->getUsage();
            return new ApiStatus(
                true,
                $usage->character?->count ?? 0,
                $usage->character?->limit ?? 0,
                $key->isSettingKey,
                $key->isCustomKey,
                $key->isFree
            );
        } catch (DeepLException) {
            return new ApiStatus(false, 0, 0, $key->isSettingKey, $key->isCustomKey, $key->isFree);
        }
    }
}
