<?php

namespace App\Support\RichContent;

/** Only a repeated server read-boundary normalization can construct public HTML. */
final readonly class RenderSafeHtml implements \JsonSerializable
{
    use DoesNotSerialize;

    private function __construct(private string $html, public string $fingerprint) {}

    public static function fromCanonical(string $table, string $column, CanonicalHtml $canonical, ContentPolicy $policy): self
    {
        $normalizer = new StructuralNormalizer($policy, FieldProfiles::compact($table, $column), render: true);

        return new self($normalizer->normalize($canonical->toHtml()), $policy->fingerprint());
    }

    public function toHtml(): string
    {
        return $this->html;
    }

    /** @return array{html: string, policy: string} */
    public function publicValue(): array
    {
        return ['html' => $this->html, 'policy' => $this->fingerprint];
    }
}
