<?php

namespace App\Modules\Cms\Http;

use App\Modules\Cms\Models\Media;
use App\Modules\Cms\SiteContentService;
use App\Modules\Customers\Models\Review;
use App\Modules\Floor\Models\Branch;
use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Identity\RolePermissions;
use App\Modules\Menu\Models\Category;
use App\Modules\Menu\Models\Product;
use App\Modules\Platform\Models\Tenant;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

/**
 * Public restaurant website (spec P2A-01/P2A-03). Bengali-first with
 * an English toggle; menu prices and availability come from the same
 * branch data the POS uses, so an 86 in the kitchen shows here too.
 */
class PublicSiteController
{
    public function __construct(private readonly SiteContentService $contents) {}

    public function home(Request $request, Tenant $tenant): View
    {
        [$locale, $branch] = $this->context($request, $tenant);
        $preview = $this->isPreview($request, $tenant);
        $sections = $preview
            ? $this->contents->draftSections($tenant, $locale)
            : $this->contents->publishedSections($tenant, $locale);

        return view('public.home', [
            'tenant' => $tenant,
            'branch' => $branch,
            'locale' => $locale,
            'preview' => $preview,
            'sections' => $sections,
            'media' => $this->mediaMap($tenant),
            'menuPreview' => $this->menu($branch, $request)->take(2),
            'branches' => $this->branches($tenant),
            'reviews' => Review::query()
                ->where('branch_id', $branch->id)
                ->where('is_visible', true)
                ->with('customer')
                ->latest()
                ->limit(6)
                ->get(),
            'averageRating' => Review::query()
                ->where('branch_id', $branch->id)
                ->where('is_visible', true)
                ->avg('rating'),
        ]);
    }

    public function menuPage(Request $request, Tenant $tenant): View
    {
        [$locale, $branch] = $this->context($request, $tenant);

        return view('public.menu', [
            'tenant' => $tenant,
            'branch' => $branch,
            'locale' => $locale,
            'sections' => $this->contents->publishedSections($tenant, $locale),
            'media' => $this->mediaMap($tenant),
            'categories' => $this->menu($branch, $request),
            'branches' => $this->branches($tenant),
            'filters' => [
                'q' => (string) $request->query('q', ''),
                'category' => (string) $request->query('category', ''),
                'dietary' => (string) $request->query('dietary', ''),
                'avoid' => (string) $request->query('avoid', ''),
                'spice' => (string) $request->query('spice', ''),
            ],
            'allCategories' => Category::query()->where('is_active', true)->orderBy('sort_order')->get(),
            'dietaryTags' => $this->tagOptions('dietary_tags'),
            'allergens' => $this->tagOptions('allergens'),
        ]);
    }

    public function item(Request $request, Tenant $tenant, Product $product): View
    {
        [$locale, $branch] = $this->context($request, $tenant);
        abort_unless($product->tenant_id === $tenant->id, 404);
        $product->load(['branchProducts', 'category.modifierGroups.modifiers', 'modifierGroups.modifiers']);

        return view('public.item', [
            'tenant' => $tenant,
            'branch' => $branch,
            'locale' => $locale,
            'product' => $product,
            'available' => $product->isOrderableAt($branch),
            'price' => $product->priceForBranch($branch),
            'branches' => $this->branches($tenant),
            'sections' => $this->contents->publishedSections($tenant, $locale),
            'media' => $this->mediaMap($tenant),
        ]);
    }

    /**
     * Draft preview is only for active members who may edit the
     * website (owner/manager per the role matrix). Suspended or
     * unauthorized members see the published site like any guest.
     */
    private function isPreview(Request $request, Tenant $tenant): bool
    {
        if (! $request->boolean('preview') || $request->user() === null) {
            return false;
        }

        $membership = TenantMembership::query()
            ->where('tenant_id', $tenant->id)
            ->where('user_id', $request->user()->id)
            ->first();

        return RolePermissions::allows($membership, 'cms.edit');
    }

    /** @return array{0: string, 1: Branch} */
    private function context(Request $request, Tenant $tenant): array
    {
        app(TenantContext::class)->set($tenant);

        // Language: explicit toggle wins, then the visitor's saved
        // choice for this restaurant, then the tenant's configured
        // default language, with Bengali as the final fallback.
        $localeKey = 'public_locale:'.$tenant->id;
        $locale = $request->query('lang');
        if (in_array($locale, SiteContentService::LOCALES, true)) {
            $request->session()->put($localeKey, $locale);
        }
        $locale = $request->session()->get($localeKey, $tenant->default_locale);
        if (! in_array($locale, SiteContentService::LOCALES, true)) {
            $locale = 'bn';
        }

        // Branch: an explicit choice is remembered for this
        // restaurant so prices and availability stay consistent
        // across navigation, filters and language switches.
        $branchKey = 'public_branch:'.$tenant->id;
        $branchSlug = $request->query('branch') ?: $request->session()->get($branchKey);
        $branch = Branch::query()
            ->where('tenant_id', $tenant->id)
            ->where('is_active', true)
            ->when($branchSlug, fn ($q, $slug) => $q->where('slug', $slug))
            ->orderBy('id')
            ->firstOrFail();
        $request->session()->put($branchKey, $branch->slug);

        return [$locale, $branch];
    }

    /** @return Collection<int, Branch> */
    private function branches(Tenant $tenant)
    {
        return Branch::query()->where('tenant_id', $tenant->id)->where('is_active', true)->orderBy('id')->get();
    }

    /** @return array<int, Media> */
    private function mediaMap(Tenant $tenant): array
    {
        return Media::withoutTenantScope()->where('tenant_id', $tenant->id)->get()->keyBy('id')->all();
    }

    /**
     * Full public menu for a branch: every active product with its
     * live branch price; 86'd items stay visible but marked
     * unavailable (spec: branch availability, 86 sync).
     *
     * @return Collection<int, Category>
     */
    private function menu(Branch $branch, Request $request)
    {
        $q = trim((string) $request->query('q', ''));
        $dietary = (string) $request->query('dietary', '');
        $avoid = (string) $request->query('avoid', '');
        $spice = $request->query('spice');

        return Category::query()
            ->where('is_active', true)
            ->when($request->query('category'), fn ($query, $id) => $query->where('id', (int) $id))
            ->orderBy('sort_order')
            ->with(['products' => fn ($query) => $query->orderBy('sort_order')->with('branchProducts', 'modifierGroups.modifiers')])
            ->get()
            ->map(function (Category $category) use ($branch, $q, $dietary, $avoid, $spice) {
                $category->setRelation('products', $category->products
                    ->filter(function (Product $p) use ($q, $dietary, $avoid, $spice) {
                        if ($q !== '' && ! str_contains(mb_strtolower($p->name_en.' '.$p->name_bn), mb_strtolower($q))) {
                            return false;
                        }
                        if ($dietary !== '' && ! in_array($dietary, $p->dietary_tags ?? [], true)) {
                            return false;
                        }
                        if ($avoid !== '') {
                            // Conservative: items without confirmed
                            // allergen data are excluded, never
                            // treated as allergen-free.
                            if (! $p->allergens_verified || in_array($avoid, $p->allergens ?? [], true)) {
                                return false;
                            }
                        }
                        if ($spice !== null && $spice !== '' && $p->spice_level > (int) $spice) {
                            return false;
                        }

                        return true;
                    })
                    ->map(function (Product $p) use ($branch) {
                        $p->setAttribute('public_price_minor', $p->priceForBranch($branch));
                        $p->setAttribute('public_available', $p->isOrderableAt($branch));

                        return $p;
                    })
                    ->values());

                return $category;
            })
            ->filter(fn (Category $c) => $c->products->isNotEmpty())
            ->values();
    }

    /** @return array<int, string> */
    private function tagOptions(string $column): array
    {
        return Product::query()->pluck($column)
            ->flatten()->filter()->unique()->sort()->values()->all();
    }
}
