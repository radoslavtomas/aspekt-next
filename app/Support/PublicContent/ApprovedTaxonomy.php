<?php

namespace App\Support\PublicContent;

use App\Data\PublicContent\Category;
use App\Data\PublicContent\Navigation;
use App\Enums\Locale;
use Illuminate\Database\ConnectionInterface;
use stdClass;

final readonly class ApprovedTaxonomy
{
    /** @param list<stdClass> $categories */
    private function __construct(private stdClass $navigation, private array $categories, private SectionBinding $binding) {}

    public static function resolve(ConnectionInterface $db, TargetRegistry $targets, ContentKind $kind, string $section, Locale $locale): ?Navigation
    {
        $binding = $targets->binding($kind, $section);
        if ($binding === null || $binding->navigationId === null) {
            return null;
        }
        $rows = $db->table('navigations')->select(['id', 'name_sk', 'name_en', 'position'])
            ->where('id', $binding->navigationId)->where('section_key', $section)->limit(2)->get();
        if ($rows->count() !== 1) {
            return null;
        }
        $categories = $db->table('categories')->select(['id', 'name_sk', 'name_en', 'url', 'position', 'is_dynamic'])
            ->where('navigation_id', $binding->navigationId)->where('active', true)
            ->orderBy('position')->orderBy('id')->limit(501)->get()->all();
        if (count($categories) > 500) {
            return null;
        }

        return new Navigation(new self($rows->first(), $categories, $binding));
    }

    /** @return array<string, mixed> */
    public function category(int $index): array
    {
        $row = $this->categories[$index] ?? throw new \InvalidArgumentException('unknown_public_category');

        return ['id' => Decimal::value($row->id, true), 'sectionKey' => $this->binding->sectionKey,
            'nameSk' => $row->name_sk, 'nameEn' => $row->name_en, 'url' => $this->binding->url($row->url),
            'position' => Decimal::integer($row->position), 'dynamic' => match ($row->is_dynamic) {
                true, 1, '1' => true, false, 0, '0' => false,
                default => throw new \InvalidArgumentException('invalid_category_flag'),
            }];
    }

    /** @return array<string, mixed> */
    public function navigation(): array
    {
        $categories = [];
        foreach (array_keys($this->categories) as $index) {
            $categories[] = (new Category($this, $index))->toArray();
        }

        return ['sectionKey' => $this->binding->sectionKey, 'nameSk' => $this->navigation->name_sk,
            'nameEn' => $this->navigation->name_en, 'url' => $this->binding->basePath,
            'position' => Decimal::integer($this->navigation->position), 'categories' => $categories];
    }
}
