<?php

namespace App\Support\PublicContent;

use App\Data\PublicContent\BlogDetail;
use App\Data\PublicContent\BlogList;
use App\Data\PublicContent\BookDetail;
use App\Data\PublicContent\BookList;
use App\Data\PublicContent\EntityData;
use App\Data\PublicContent\EventDetail;
use App\Data\PublicContent\EventList;
use App\Data\PublicContent\PageDetail;
use App\Data\PublicContent\PageList;
use App\Data\PublicContent\PersonDetail;
use App\Data\PublicContent\PersonList;
use App\Data\PublicContent\PublicAsset;
use App\Data\PublicContent\PublicLink;
use App\Data\PublicContent\RichValue;
use App\Support\Media\MediaResolver;
use App\Support\RichContent\ContentPolicy;
use App\Support\RichContent\RichContentRejected;
use App\Support\RichContent\RichContentService;
use DateTimeImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use stdClass;

/**
 * Opaque capability: no row/model factory, public constructor or hydration path.
 * Only this database-filtered selection can authorize an entity DTO projection.
 */
final readonly class ApprovedRecord
{
    public const MAX_ATTACHMENTS = 100;

    /** @param list<array<string, mixed>> $files
     * @param  list<array<string, mixed>>  $downloads
     */
    private function __construct(
        private stdClass $row,
        private Lookup $lookup,
        private SectionBinding $binding,
        private ContentPolicy $policy,
        private bool $detail,
        private array $files = [],
        private array $downloads = [],
    ) {}

    public static function resolve(ConnectionInterface $db, TargetRegistry $targets, Lookup $lookup, ContentPolicy $policy, DateTimeImmutable $now): Resolution
    {
        $binding = self::configured($targets, $lookup);
        if ($binding === null) {
            return new Resolution(ResolutionStatus::Unconfigured);
        }
        $query = self::base($db, $lookup, $binding, $now, true);
        $key = $lookup->kind === ContentKind::Page ? 'page_key' : 'slug';
        $rows = $query->where($key, $lookup->slug)->limit(2)->get();
        if ($rows->count() > 1) {
            return new Resolution(ResolutionStatus::Ambiguous);
        }
        $alias = $targets->alias($lookup);
        if ($rows->isNotEmpty()) {
            if ($alias !== null) {
                return new Resolution(ResolutionStatus::Ambiguous);
            }
            try {
                $row = $rows->first();
                if (isset($row->canonical_collision)) {
                    return new Resolution(ResolutionStatus::Ambiguous);
                }
                $files = [];
                $downloads = [];
                if (in_array($lookup->kind, [ContentKind::Book, ContentKind::Blog], true)) {
                    $files = self::attachments($db, $lookup->kind, Decimal::value($row->id, true), 'file');
                    $downloads = self::attachments($db, $lookup->kind, Decimal::value($row->id, true), 'download');
                }
                $record = new self($row, $lookup, $binding, $policy, true, $files, $downloads);

                return new Resolution(ResolutionStatus::Found, $record->dto(), component: $lookup->kind->component());
            } catch (RichContentRejected|\InvalidArgumentException) {
                return new Resolution(ResolutionStatus::NotFound);
            }
        }
        if ($alias === null) {
            return new Resolution(ResolutionStatus::NotFound);
        }
        // An alias cannot repurpose any stored canonical key, including hidden rows.
        $source = $db->table($lookup->kind->value)->where($key, $lookup->slug);
        if ($lookup->kind === ContentKind::Blog) {
            $source->where('blog_type_id', $binding->navigationId);
        }
        if ($lookup->kind === ContentKind::Person) {
            $source->where('type_id', $lookup->personType);
        }
        if ($source->exists()) {
            return new Resolution(ResolutionStatus::Ambiguous);
        }
        $target = $lookup->withSlug($alias->to);
        if ($targets->alias($target) !== null) {
            return new Resolution(ResolutionStatus::Unconfigured);
        }
        // The exact same visibility/type/section/category/language query applies.
        $destination = self::resolve($db, $targets, $target, $policy, $now);
        if ($destination->status !== ResolutionStatus::Found) {
            return new Resolution($destination->status);
        }

        return new Resolution(ResolutionStatus::Redirect, redirect: $binding->url($alias->to));
    }

    /** @return list<EntityData> */
    public static function listing(ConnectionInterface $db, TargetRegistry $targets, Lookup $lookup, ContentPolicy $policy, DateTimeImmutable $now, int $limit): array
    {
        if ($limit < 1 || $limit > 100) {
            throw new \InvalidArgumentException('invalid_public_list_limit');
        }
        $binding = self::configured($targets, $lookup);
        if ($binding === null) {
            return [];
        }
        $rows = self::base($db, $lookup, $binding, $now, false)->orderBy($lookup->kind->value.'.id')->limit($limit)->get();
        $result = [];
        foreach ($rows as $row) {
            try {
                $result[] = (new self($row, $lookup, $binding, $policy, false))->dto();
            } catch (RichContentRejected|\InvalidArgumentException) {
                // A malformed private row never yields a partial public contract.
            }
        }

        return $result;
    }

    private static function configured(TargetRegistry $targets, Lookup $lookup): ?SectionBinding
    {
        $binding = $targets->binding($lookup->kind, $lookup->sectionKey);
        if ($binding === null || ($lookup->kind === ContentKind::Person && $lookup->personType === null)
            || ($lookup->category->id !== null && (! in_array($lookup->kind, [ContentKind::Book, ContentKind::Blog], true) || $binding->navigationId === null))) {
            return null;
        }

        return $binding;
    }

    private static function base(ConnectionInterface $db, Lookup $lookup, SectionBinding $binding, DateTimeImmutable $now, bool $detail): Builder
    {
        if ($now->getOffset() !== 0) {
            throw new \InvalidArgumentException('explicit_utc_clock_required');
        }
        $table = $lookup->kind->value;
        $query = $db->table($table)->select(array_map(static fn (string $column): string => $table.'.'.$column, self::columns($lookup->kind, $detail)));
        if ($lookup->kind === ContentKind::Page) {
            $query->whereIn('page_key', $binding->pageKeys);
        } else {
            $query->where('published', true)->whereIn('language', $lookup->languages);
            // Canonical URL namespaces do not change with visibility, locale or category.
            // Keep native database equality/collation; never choose a first colliding row.
            $collision = $db->table($table.' as collision')->select('collision.id')
                ->whereColumn('collision.slug', $table.'.slug')
                ->whereColumn('collision.id', '<>', $table.'.id')->limit(1);
            if ($lookup->kind === ContentKind::Blog) {
                $collision->where('collision.blog_type_id', $binding->navigationId);
            }
            if ($lookup->kind === ContentKind::Person) {
                $collision->where('collision.type_id', $lookup->personType);
            }
            $query->selectSub($collision, 'canonical_collision');
        }
        if ($lookup->kind === ContentKind::Book || $lookup->kind === ContentKind::Blog) {
            $schedule = $lookup->kind === ContentKind::Book ? 'published_at' : 'publish_at';
            $query->whereNotNull($schedule)->where($schedule, '<', $now->format('Y-m-d H:i:s'));
        }
        if ($lookup->kind === ContentKind::Blog) {
            $query->where('blog_type_id', $binding->navigationId)->whereExists(function (Builder $q) use ($binding): void {
                $q->select('navigations.id')->from('navigations')->whereColumn('navigations.id', 'blogs.blog_type_id')->where('navigations.section_key', $binding->sectionKey);
            });
        }
        if ($lookup->kind === ContentKind::Person) {
            $query->where('type_id', $lookup->personType);
        }
        if ($lookup->category->id !== null) {
            $owner = $lookup->kind === ContentKind::Book ? 'book' : 'blog';
            $query->whereExists(function (Builder $q) use ($lookup, $binding, $owner, $table): void {
                $q->select($owner.'_category.id')->from($owner.'_category')
                    ->join('categories', 'categories.id', '=', $owner.'_category.category_id')
                    ->join('navigations', 'navigations.id', '=', 'categories.navigation_id')
                    ->whereColumn($owner.'_category.'.$owner.'_id', $table.'.id')
                    ->where('categories.id', $lookup->category->id)->where('categories.active', true)
                    ->where('categories.is_dynamic', true)->where('categories.navigation_id', $binding->navigationId)
                    ->where('navigations.section_key', $binding->sectionKey);
            });
        }

        return $query;
    }

    /** @return list<string> */
    private static function columns(ContentKind $kind, bool $detail): array
    {
        if ($kind === ContentKind::Page) {
            return ['id', 'page_key', 'name_sk', 'name_en', ...($detail ? ['body_sk', 'body_en'] : [])];
        }
        $common = ['id', 'slug', 'title', 'language', 'teaser'];
        $columns = match ($kind) {
            ContentKind::Book => ['subtitle', 'cover', 'authors', 'is_product', 'is_ebook', 'aspekt_price', ...($detail ? ['editors', 'translation', 'body', 'sample', 'links', 'common_price', 'pages', 'isbn', 'eshop_links'] : [])],
            ContentKind::Blog => ['subtitle', 'feature_img', 'authors', ...($detail ? ['authors_cite', 'body', 'links'] : [])],
            ContentKind::Event => ['subtitle', 'feature_img', 'date_start', 'date_end', 'time_start', 'time_end', 'place', ...($detail ? ['body', 'links'] : [])],
            ContentKind::Person => ['avatar', 'type_id', ...($detail ? ['body', 'links'] : [])],
        };

        return [...$common, ...$columns];
    }

    /** @return list<array<string, mixed>> */
    private static function attachments(ConnectionInterface $db, ContentKind $kind, string $id, string $relation): array
    {
        $owner = $kind === ContentKind::Book ? 'book' : 'blog';
        $table = $relation === 'file' ? 'files' : 'downloads';

        $rows = $db->table($table)->select([$table.'.id', $table.'.filename', $table.'.filepath'])
            ->join($owner.'_'.$relation, $owner.'_'.$relation.'.'.$relation.'_id', '=', $table.'.id')
            ->where($owner.'_'.$relation.'.'.$owner.'_id', $id)->orderBy($table.'.id')->limit(self::MAX_ATTACHMENTS + 1)->get();
        if ($rows->count() > self::MAX_ATTACHMENTS) {
            throw new \InvalidArgumentException('public_attachment_budget_exceeded');
        }

        return $rows->map(static fn (stdClass $row): array => ['id' => Decimal::value($row->id, true), 'filename' => $row->filename, 'filepath' => $row->filepath])->all();
    }

    private function dto(): EntityData
    {
        return match ($this->lookup->kind) {
            ContentKind::Book => $this->detail ? new BookDetail($this) : new BookList($this),
            ContentKind::Blog => $this->detail ? new BlogDetail($this) : new BlogList($this),
            ContentKind::Event => $this->detail ? new EventDetail($this) : new EventList($this),
            ContentKind::Person => $this->detail ? new PersonDetail($this) : new PersonList($this),
            ContentKind::Page => $this->detail ? new PageDetail($this) : new PageList($this),
        };
    }

    /** @internal DTO-only projection; no input array/row accepted.
     * @return array<string, mixed>
     */
    public function project(ContentKind $expected, bool $detail): array
    {
        if ($expected !== $this->lookup->kind || $detail !== $this->detail) {
            throw new \InvalidArgumentException('invalid_record_capability');
        }
        $r = $this->row;
        if ($expected === ContentKind::Page) {
            $data = ['id' => Decimal::value($r->id, true), 'nameSk' => $r->name_sk, 'nameEn' => $r->name_en, 'url' => $this->binding->url($r->page_key)];

            return $detail ? $data + ['bodySk' => $this->rich('body_sk'), 'bodyEn' => $this->rich('body_en')] : $data;
        }
        $data = ['id' => Decimal::value($r->id, true), 'title' => $r->title];
        if ($expected !== ContentKind::Person) {
            $data['subtitle'] = $r->subtitle;
        }
        $data += ['url' => isset($r->canonical_collision) ? null : $this->binding->url($r->slug), 'language' => $r->language, 'teaser' => $this->rich('teaser'),
            'image' => $this->image(match ($expected) {
                ContentKind::Book => $r->cover, ContentKind::Person => $r->avatar, default => $r->feature_img,
            })];
        $data += match ($expected) {
            ContentKind::Book => ['authors' => $r->authors, 'isProduct' => self::boolean($r->is_product), 'isEbook' => self::boolean($r->is_ebook), 'aspektPriceCents' => Decimal::nullable($r->aspekt_price)],
            ContentKind::Blog => ['authors' => $r->authors, 'sectionKey' => $this->binding->sectionKey],
            ContentKind::Event => ['dateStart' => $r->date_start, 'dateEnd' => $r->date_end, 'timeStart' => $r->time_start, 'timeEnd' => $r->time_end, 'place' => $r->place],
            ContentKind::Person => ['typeId' => Decimal::integer($r->type_id)],
        };
        if (! $detail) {
            return $data;
        }
        $data += match ($expected) {
            ContentKind::Book => ['editors' => $r->editors, 'translation' => $r->translation, 'body' => $this->rich('body'),
                'sample' => $this->rich('sample'), 'links' => $this->rich('links'), 'commonPriceCents' => Decimal::nullable($r->common_price),
                'pages' => $r->pages === null ? null : Decimal::integer($r->pages), 'isbn' => $r->isbn,
                'retailerLinks' => array_map(static fn (PublicLink $link): array => $link->toArray(), RetailerLinks::fromStored($r->eshop_links, $this->policy)->links()),
                'files' => $this->media($this->files, 'file'), 'downloads' => $this->media($this->downloads, 'download')],
            ContentKind::Blog => ['authorsCite' => $r->authors_cite, 'body' => $this->rich('body'), 'links' => $this->rich('links'),
                'files' => $this->media($this->files, 'file'), 'downloads' => $this->media($this->downloads, 'download')],
            ContentKind::Event, ContentKind::Person => ['body' => $this->rich('body'), 'links' => $this->rich('links')],
        };

        return $data;
    }

    private static function boolean(mixed $value): bool
    {
        return match ($value) {
            true, 1, '1' => true, false, 0, '0' => false,
            default => throw new \InvalidArgumentException('invalid_boolean'),
        };
    }

    /** @return array{html: string, policy: string}|null */
    private function rich(string $column): ?array
    {
        $p = $this->policy;
        $uiPolicy = new ContentPolicy(
            $p->maxBytes, $p->maxNodes, $p->maxDepth, $p->maxAttributes, $p->maxTableCells, $p->maxGridColumns,
            $p->storageOrigins, $p->verifiedMedia, $p->missingKeys, $this->lookup->locale,
        );
        $rendered = (new RichContentService)->transform($this->lookup->kind->value, $column, $this->row->{$column}, $uiPolicy)->rendered;

        return $rendered === null ? null : (new RichValue($rendered))->toArray();
    }

    /** @return array<string, mixed>|null */
    private function image(?string $reference): ?array
    {
        if ($reference === null) {
            return null;
        }
        $resolution = (new MediaResolver($this->policy))->resolveBatch([['reference' => $reference, 'purpose' => 'image', 'identity' => null]])[0];

        return PublicAsset::verified($resolution, 'image')?->toArray();
    }

    /** @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function media(array $rows, string $kind): array
    {
        $references = [];
        foreach ($rows as $row) {
            $identity = ($kind === 'file' ? 'files:' : 'downloads:').$row['id'];
            $purpose = 'download';
            foreach ($this->policy->verifiedMedia as $evidence) {
                if ($evidence->identity === $identity) {
                    $purpose = $evidence->purpose;
                    break;
                }
            }
            $references[] = ['reference' => $row['filepath'], 'purpose' => $purpose, 'identity' => $identity];
        }
        $resolutions = (new MediaResolver($this->policy))->resolveBatch($references);
        $assets = [];
        foreach ($resolutions as $i => $resolution) {
            $asset = PublicAsset::verified($resolution, $kind, $rows[$i]['filename']);
            if ($asset !== null) {
                $assets[] = $asset->toArray();
            }
        }

        return $assets;
    }
}
