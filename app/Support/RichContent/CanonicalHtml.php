<?php

namespace App\Support\RichContent;

/** Storage/editor value. Deliberately not Htmlable: canonical metadata is not a public rendering contract. */
final readonly class CanonicalHtml implements \JsonSerializable
{
    use DoesNotSerialize;

    private function __construct(private string $html) {}

    public function toHtml(): string
    {
        return $this->html;
    }

    /** The only constructor path processes untrusted input; no fromString/fromSafe escape hatch. */
    public static function transform(string $table, string $column, ?string $html, ContentPolicy $policy): TransformationResult
    {
        $compact = FieldProfiles::compact($table, $column);
        if ($html === null) {
            return new TransformationResult(null, null, [], [], [], $policy->fingerprint());
        }
        $normalizer = new StructuralNormalizer($policy, $compact);
        $canonical = new self($normalizer->normalize($html));
        $rendered = RenderSafeHtml::fromCanonical($table, $column, $canonical, $policy);

        return new TransformationResult($canonical, $rendered, $normalizer->issues(), $normalizer->assets,
            $normalizer->embeds, $policy->fingerprint(), $normalizer->media());
    }
}
