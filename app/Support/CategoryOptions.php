<?php

namespace App\Support;

use App\Models\Category;
use Illuminate\Support\Collection;

/**
 * The category choices offered to shops: the active departments, each with its active sub-categories, in
 * name order. Used by the product form's grouped box and the bulk "Move to category" tool.
 */
class CategoryOptions
{
    /** @return Collection<int, Category> departments, each with ->children loaded */
    public static function grouped(): Collection
    {
        return Category::active()->root()
            ->with(['children' => fn ($q) => $q->active()])
            ->get()
            ->each(fn (Category $d) => $d->setRelation('children', $d->children->sortBy(fn (Category $c) => $c->localized_name)->values()))
            ->sortBy(fn (Category $d) => $d->localized_name)
            ->values();
    }

    /** "Department › Sub-category" (or just the department) for a category id; null when it is not on offer. */
    public static function label(int $id): ?string
    {
        $category = Category::active()->with('parent')->find($id);
        if (! $category || ($category->parent_id !== null && (! $category->parent || $category->parent->status !== 'active'))) {
            return null;
        }

        return $category->parent ? $category->parent->localized_name.' › '.$category->localized_name : $category->localized_name;
    }
}
