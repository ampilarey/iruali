<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Product;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Admin → Categories: the departments and their sub-categories (one level). A sub-category is added under a
 * department, renamed, switched off, or deleted (its products move to the department). The product form,
 * the shop's category pages and the listing helper read the same table.
 */
class CategoryController extends Controller
{
    public function index()
    {
        $departments = Category::root()
            ->with(['children' => fn ($q) => $q->withCount('products')->orderByRaw('CAST(name AS CHAR)')])
            ->withCount('products')
            ->get()
            ->sortBy(fn (Category $c) => $c->getTranslation('name', 'en', false))
            ->values();

        return view('admin.categories.index', ['departments' => $departments]);
    }

    /** A new sub-category under a department. */
    public function store(Request $request)
    {
        $data = $this->validated($request);
        $parent = Category::root()->findOrFail($data['parent_id']);

        $category = Category::create([
            'name' => array_filter(['en' => $data['name_en'], 'dv' => $data['name_dv'] ?? null]),
            'description' => array_filter(['en' => $data['description_en'] ?? null, 'dv' => $data['description_dv'] ?? null]),
            'slug' => $this->freeSlug($data['name_en'], $parent),
            'parent_id' => $parent->id,
            'status' => 'active',
        ]);
        Audit::record('category.created', $category, ['name' => $data['name_en'], 'parent' => $parent->getTranslation('name', 'en', false)]);

        return redirect()->route('admin.categories', ['#dept-'.$parent->id])->with('success', $data['name_en'].' added under '.$parent->getTranslation('name', 'en', false).'.');
    }

    /** Rename, re-describe or switch a category on or off (a department or a sub-category). */
    public function update(Request $request, Category $category)
    {
        $data = $this->validated($request, $category);

        $category->update([
            'name' => array_filter(['en' => $data['name_en'], 'dv' => $data['name_dv'] ?? null]),
            'description' => array_filter(['en' => $data['description_en'] ?? null, 'dv' => $data['description_dv'] ?? null]),
            'status' => ! empty($data['active']) ? 'active' : 'inactive',
        ]);
        Audit::record('category.updated', $category, ['name' => $data['name_en'], 'status' => $category->status]);

        return redirect()->route('admin.categories', ['#dept-'.($category->parent_id ?: $category->id)])->with('success', $data['name_en'].' saved.');
    }

    /** Delete a sub-category: its products move up to the department first. Departments are not deleted. */
    public function destroy(Category $category)
    {
        abort_if($category->parent_id === null, 422, 'Departments cannot be deleted; switch one off instead.');
        $parent = $category->parent;
        $moved = DB::transaction(function () use ($category, $parent) {
            $moved = Product::withTrashed()->where('category_id', $category->id)->update(['category_id' => $parent->id]);
            $category->delete();

            return $moved;
        });
        Audit::record('category.deleted', $parent, ['name' => $category->getTranslation('name', 'en', false), 'products_moved' => $moved]);

        return redirect()->route('admin.categories', ['#dept-'.$parent->id])
            ->with('success', $category->getTranslation('name', 'en', false).' deleted.'.($moved ? ' '.$moved.' '.Str::plural('product', $moved).' moved to '.$parent->getTranslation('name', 'en', false).'.' : ''));
    }

    /** @return array<string, mixed> */
    protected function validated(Request $request, ?Category $category = null): array
    {
        return $request->validate([
            'parent_id' => [$category ? 'nullable' : 'required', 'integer', Rule::exists('categories', 'id')->whereNull('parent_id')],
            'name_en' => ['required', 'string', 'max:80'],
            'name_dv' => ['nullable', 'string', 'max:80'],
            'description_en' => ['nullable', 'string', 'max:300'],
            'description_dv' => ['nullable', 'string', 'max:300'],
            'active' => ['nullable', 'boolean'],
        ], [], ['name_en' => 'name', 'name_dv' => 'Dhivehi name']);
    }

    /** A web address for the new sub-category, from its name, that no category has yet. */
    protected function freeSlug(string $name, Category $parent): string
    {
        $base = Str::slug($name) ?: Str::slug($parent->slug.'-'.Str::random(4));
        $slug = $base;
        for ($n = 2; Category::where('slug', $slug)->exists(); $n++) {
            $slug = $base.'-'.$n;
        }

        return $slug;
    }
}
