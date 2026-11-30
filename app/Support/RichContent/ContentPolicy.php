<?php

namespace App\Support\RichContent;

use App\Enums\Locale;
use App\Support\LegacyImport\Registry;
use App\Support\Media\StoragePath;
use App\Support\Media\VerifiedMedia;
use App\Support\PublicContent\UrlPolicy;
use Composer\InstalledVersions;

final readonly class ContentPolicy implements \JsonSerializable
{
    use DoesNotSerialize;

    /** @var array<string, VerifiedMedia> */
    private array $evidenceByIdentity;

    /** @var array<string, list<VerifiedMedia>> */
    private array $evidenceByPath;

    /** @var array<string, true> */
    private array $missingKeySet;

    private string $cachedFingerprint;

    /** @param list<string> $storageOrigins
     * @param  list<VerifiedMedia>  $verifiedMedia
     * @param  list<string>  $missingKeys  Explicit caller-supplied missing evidence, never inferred from a scan.
     */
    public function __construct(
        public int $maxBytes = 262144,
        public int $maxNodes = 10000,
        public int $maxDepth = 32,
        public int $maxAttributes = 24,
        public int $maxTableCells = 1000,
        public int $maxGridColumns = 6,
        public array $storageOrigins = [],
        public array $verifiedMedia = [],
        public array $missingKeys = [],
        public Locale $renderLocale = Locale::Slovak,
    ) {
        if ($maxBytes < 1 || $maxBytes > 1048576 || $maxNodes < 1 || $maxNodes > 20000
            || $maxDepth < 1 || $maxDepth > 64 || $maxAttributes < 1 || $maxAttributes > 64
            || $maxTableCells < 1 || $maxTableCells > 2000 || $maxGridColumns < 1 || $maxGridColumns > 12
            || count($storageOrigins) > 32 || count($verifiedMedia) > 10000 || count($missingKeys) > 10000) {
            throw new \InvalidArgumentException('invalid_content_policy');
        }
        foreach ($storageOrigins as $origin) {
            $parts = parse_url($origin);
            if ($parts === false || ! in_array($parts['scheme'] ?? '', ['http', 'https'], true)
                || ! isset($parts['host']) || isset($parts['path']) || isset($parts['port'])
                || isset($parts['query']) || isset($parts['fragment']) || (new UrlPolicy)->link($origin)->url === null) {
                throw new \InvalidArgumentException('invalid_storage_origin');
            }
        }
        $identities = [];
        $paths = [];
        $verifiedKeys = [];
        foreach ($verifiedMedia as $asset) {
            if (isset($identities[$asset->identity])) {
                throw new \InvalidArgumentException('invalid_media_evidence');
            }
            $identities[$asset->identity] = $asset;
            $paths[$asset->purpose.'|'.$asset->key][] = $asset;
            $verifiedKeys[$asset->key] = true;
        }
        $missing = [];
        foreach ($missingKeys as $key) {
            if (StoragePath::normalize($key) !== $key) {
                throw new \InvalidArgumentException('invalid_missing_evidence');
            }
            if (isset($verifiedKeys[$key])) {
                throw new \InvalidArgumentException('contradictory_media_evidence');
            }
            $missing[$key] = true;
        }
        $this->evidenceByIdentity = $identities;
        $this->evidenceByPath = $paths;
        $this->missingKeySet = $missing;
        $this->cachedFingerprint = $this->calculateFingerprint();
    }

    public function withRenderLocale(Locale $locale): self
    {
        return $locale === $this->renderLocale ? $this : new self(
            $this->maxBytes, $this->maxNodes, $this->maxDepth, $this->maxAttributes,
            $this->maxTableCells, $this->maxGridColumns, $this->storageOrigins,
            $this->verifiedMedia, $this->missingKeys, $locale,
        );
    }

    /** Duplicate path identities deliberately require explicit identity evidence. */
    public function verifiedReference(string $key, string $purpose, ?string $identity): ?VerifiedMedia
    {
        if ($identity !== null) {
            $asset = $this->evidenceByIdentity[$identity] ?? null;

            return $asset !== null && $asset->key === $key && $asset->purpose === $purpose ? $asset : null;
        }
        $matches = $this->evidenceByPath[$purpose.'|'.$key] ?? [];

        return count($matches) === 1 ? $matches[0] : null;
    }

    public function isMissing(string $key): bool
    {
        return isset($this->missingKeySet[$key]);
    }

    public function fingerprint(): string
    {
        return $this->cachedFingerprint;
    }

    private function calculateFingerprint(): string
    {
        $evidence = array_map(static fn (VerifiedMedia $asset): array => get_object_vars($asset), $this->verifiedMedia);
        usort($evidence, static fn (array $a, array $b): int => strcmp($a['identity'], $b['identity']));
        $origins = $this->storageOrigins;
        $missing = $this->missingKeys;
        sort($origins);
        sort($missing);
        $fields = [];
        foreach (Registry::tables() as $table) {
            foreach (Registry::richFields($table) as $column) {
                $fields[$table.'.'.$column] = FieldProfiles::compact($table, $column) ? 'compact' : 'full';
            }
        }

        return 'rcm1-'.hash('sha256', json_encode([
            'rules' => RichContentService::RULES_VERSION,
            'elements' => StructuralNormalizer::ELEMENTS,
            'tokens' => StyleTokens::VERSION,
            'profiles' => FieldProfiles::VERSION,
            'fields' => $fields, 'layouts' => StructuralNormalizer::LAYOUTS, 'breakpoints' => StructuralNormalizer::BREAKPOINTS,
            'url' => UrlPolicy::VERSION, 'storage' => StoragePath::VERSION,
            'formats' => VerifiedMedia::FORMATS, 'extensions' => StoragePath::EXTENSIONS,
            'limits' => [$this->maxBytes, $this->maxNodes, $this->maxDepth, $this->maxAttributes, $this->maxTableCells, $this->maxGridColumns],
            'origins' => $origins, 'evidence' => $evidence, 'missing' => $missing,
            'render_locale' => $this->renderLocale->value,
            'dependencies' => ['symfony/html-sanitizer' => InstalledVersions::getVersion('symfony/html-sanitizer'),
                'php' => PHP_VERSION, 'libxml' => LIBXML_DOTTED_VERSION,
                'filament/forms' => InstalledVersions::getVersion('filament/forms'), 'ueberdosis/tiptap-php' => InstalledVersions::getVersion('ueberdosis/tiptap-php')],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
