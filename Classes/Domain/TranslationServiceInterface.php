<?php

declare(strict_types=1);

namespace Sitegeist\LostInTranslation\Domain;

interface TranslationServiceInterface
{
    /**
     * @param array<string,string> $texts
     * @param string $targetLanguage
     * @param string|null $sourceLanguage
     * @param bool $useCache Whether the cached translations may be used. A translation that is
     *                      fetched from the API is stored in the cache either way, so the cache
     *                      does not keep a translation that is known to be outdated.
     * @return array<string,string>
     */
    public function translate(array $texts, string $targetLanguage, ?string $sourceLanguage = null, bool $useCache = true): array;

    public function getStatus(): ApiStatus;
}
