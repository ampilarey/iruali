<?php

namespace Tests\Feature\Business;

use App\Business\Support\BusinessContext;
use App\Business\Support\MissingShop;
use App\Business\Support\OfShop;
use App\Business\Support\ShopMismatch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * One shop never sees or changes another shop's Business tools records (docs/BUSINESS_TOOLS_BUILD.md →
 * "One scope for every model"). Every model in app/Business/Models must use OfShop (by extending
 * BusinessModel) and have a shop_id column; the OfShop rules themselves are proven on a stand-in
 * BusinessModel, so they hold for every model that extends it.
 */
class ShopIsolationTest extends TestCase
{
    use RefreshDatabase;

    /** @return list<class-string<Model>> */
    protected function businessModels(): array
    {
        $models = [];
        foreach (glob(app_path('Business/Models').'/*.php') ?: [] as $file) {
            $class = 'App\\Business\\Models\\'.basename($file, '.php');
            if (class_exists($class) && is_subclass_of($class, Model::class) && ! (new \ReflectionClass($class))->isAbstract()) {
                $models[] = $class;
            }
        }

        return $models;
    }

    public function test_every_business_model_is_kept_to_its_shop(): void
    {
        foreach ($this->businessModels() as $class) {
            $this->assertContains(OfShop::class, class_uses_recursive($class), "{$class} must use App\\Business\\Support\\OfShop");
            $table = (new $class)->getTable();
            $this->assertTrue(Schema::hasColumn($table, 'shop_id'), "{$table} must have a shop_id column");
        }
        $this->assertTrue(true); // passes with no models yet (part 0)
    }

    protected function standIn(): Model
    {
        Schema::create('biz_isolation_probe', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('shop_id')->index();
            $table->string('name');
        });

        return new class extends \App\Business\Models\BusinessModel
        {
            protected $table = 'biz_isolation_probe';

            protected $fillable = ['name', 'shop_id'];

            public $timestamps = false;
        };
    }

    public function test_a_shop_reads_changes_and_deletes_only_its_own_records(): void
    {
        $model = $this->standIn();
        $mine = BusinessContext::for(1, fn () => $model->newQuery()->create(['name' => 'Shop 1 fish']));
        BusinessContext::for(2, fn () => $model->newQuery()->create(['name' => 'Shop 2 fish']));
        $this->assertSame(1, (int) $mine->getAttribute('shop_id'), 'a new record takes the shop that is set');

        // Shop 2 cannot read shop 1's record, by list or by id
        BusinessContext::for(2, function () use ($model, $mine) {
            $this->assertSame(['Shop 2 fish'], $model->newQuery()->pluck('name')->all());
            $this->assertNull($model->newQuery()->find($mine->getKey()));
            // ... nor change or delete it through a query
            $this->assertSame(0, $model->newQuery()->whereKey($mine->getKey())->update(['name' => 'taken']));
            $this->assertSame(0, $model->newQuery()->whereKey($mine->getKey())->delete());
        });

        // A record loaded for shop 1 cannot be saved or deleted while shop 2 is set
        BusinessContext::for(2, function () use ($mine) {
            $mine->setAttribute('name', 'taken');
            $this->assertThrows(fn () => $mine->save(), ShopMismatch::class);
            $this->assertThrows(fn () => $mine->delete(), ShopMismatch::class);
        });
        $this->assertSame('Shop 1 fish', DB::table('biz_isolation_probe')->where('id', $mine->getKey())->value('name'));

        // Nor moved to another shop, nor made for another shop
        BusinessContext::for(1, function () use ($model, $mine) {
            $fresh = $model->newQuery()->findOrFail($mine->getKey());
            $fresh->setAttribute('shop_id', 2);
            $this->assertThrows(fn () => $fresh->save(), ShopMismatch::class);
            $this->assertThrows(fn () => $model->newQuery()->create(['name' => 'sneaky', 'shop_id' => 2]), ShopMismatch::class);
            // Its own shop changes and deletes it as usual
            $fresh->setAttribute('shop_id', 1);
            $fresh->setAttribute('name', 'Shop 1 tuna');
            $fresh->save();
            $this->assertSame('Shop 1 tuna', $model->newQuery()->whereKey($mine->getKey())->value('name'));
        });
    }

    public function test_with_no_shop_set_nothing_is_found_and_nothing_can_be_made(): void
    {
        $model = $this->standIn();
        BusinessContext::for(1, fn () => $model->newQuery()->create(['name' => 'Shop 1 fish']));

        $this->assertNull(BusinessContext::shopId(), 'for() puts back what was set before');
        $this->assertSame(0, $model->newQuery()->count());
        $this->assertThrows(fn () => $model->newQuery()->create(['name' => 'nobody']), MissingShop::class);
        $this->assertThrows(fn () => BusinessContext::requireShopId(), MissingShop::class);
        $this->assertThrows(fn () => BusinessContext::set(0), MissingShop::class);

        // A failure inside for() still puts the earlier shop back
        BusinessContext::set(7);
        try {
            BusinessContext::for(1, fn () => throw new \RuntimeException('boom'));
        } catch (\RuntimeException) {
        }
        $this->assertSame(7, BusinessContext::shopId());
    }

    public function test_the_shop_set_for_one_job_is_gone_in_the_next(): void
    {
        // On the live site each web request is a new PHP process; the queue worker clears scoped
        // instances before every job (as forgetScopedInstances does here)
        BusinessContext::set(5);
        $this->app->forgetScopedInstances();
        $this->assertNull(BusinessContext::shopId());
    }

    public function test_nothing_is_open_to_sellers_yet(): void
    {
        $this->assertSame([], collect(app('router')->getRoutes()->getRoutesByName())->keys()->filter(fn ($name) => str_starts_with($name, 'seller.business.') || str_starts_with($name, 'admin.business.'))->values()->all());
        $this->assertArrayHasKey('business', app('router')->getMiddleware());
        $this->assertSame(['people', 'stock', 'buying', 'selling', 'money', 'staff', 'processing', 'trips', 'connections'], array_keys(config('business.features')));
    }
}
