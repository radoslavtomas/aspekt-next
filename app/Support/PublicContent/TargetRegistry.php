<?php

namespace App\Support\PublicContent;

final readonly class TargetRegistry
{
    /** @param list<SectionBinding> $bindings
     * @param  list<ContentAlias>  $aliases
     */
    public function __construct(private array $bindings = [], private array $aliases = [])
    {
        $keys = [];
        foreach ($bindings as $binding) {
            $key = $binding->kind->value.':'.$binding->sectionKey;
            if (isset($keys[$key])) {
                throw new \InvalidArgumentException('duplicate_section_binding');
            }
            $keys[$key] = true;
        }
        $seen = [];
        foreach ($aliases as $alias) {
            $key = $alias->kind->value.':'.$alias->sectionKey.':'.$alias->from;
            if (isset($seen[$key])) {
                throw new \InvalidArgumentException('duplicate_alias');
            }
            $seen[$key] = true;
        }
    }

    public function binding(ContentKind $kind, string $section): ?SectionBinding
    {
        foreach ($this->bindings as $binding) {
            if ($binding->kind === $kind && $binding->sectionKey === $section) {
                return $binding;
            }
        }

        return null;
    }

    public function alias(Lookup $lookup): ?ContentAlias
    {
        foreach ($this->aliases as $alias) {
            if ($alias->kind === $lookup->kind && $alias->sectionKey === $lookup->sectionKey && $alias->from === $lookup->slug) {
                return $alias;
            }
        }

        return null;
    }
}
