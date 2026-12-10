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

    /**
     * The proofs below run on a stand-in model; this proves each real model has the same rules: none
     * overrides how records are inserted, which row a save or delete names, or how its queries are
     * built, and each one's queries, inserts, saves and deletes keep to the shop that is set.
     */
    public function test_each_real_model_keeps_the_shop_rules(): void
    {
        $kept = ['performInsert', 'setKeysForSaveQuery', 'newQuery', 'newModelQuery', 'newQueryWithoutScopes', 'newEloquentBuilder', 'newBaseQueryBuilder', 'registerGlobalScopes', 'performUpdate', 'performDeleteOnModel'];
        foreach ($this->businessModels() as $class) {
            foreach ($kept as $method) {
                $declared = (new \ReflectionMethod($class, $method))->getDeclaringClass()->getName();
                $this->assertContains($declared, [\App\Business\Models\BusinessModel::class, Model::class, \Illuminate\Database\Eloquent\Model::class], "{$class} must not override {$method}()");
            }
            new $class; // boots it, which adds its scopes
            $this->assertTrue($class::hasGlobalScope('shop'), "{$class} has the shop scope");

            [$sql, $bindings] = BusinessContext::for(4242, fn () => [$class::query()->toSql(), $class::query()->getBindings()]);
            $this->assertStringContainsString('shop_id', $sql, "{$class} queries name the shop");
            $this->assertContains(4242, $bindings, "{$class} queries are kept to the shop that is set");
            $this->assertStringContainsString('1 = 0', $class::query()->toSql(), "{$class} finds nothing with no shop set");

            try {
                (new $class)->forceFill([])->save();
                $this->fail("{$class} was made with no shop set");
            } catch (\App\Business\Support\MissingShop) {
            }

            $other = (new $class)->newFromBuilder(['id' => 1, 'shop_id' => 1]);
            foreach (['save' => fn () => $other->setAttribute('id', 2)->save(), 'delete' => fn () => $other->delete()] as $what => $act) {
                try {
                    BusinessContext::for(2, $act);
                    $this->fail("{$class}: shop 2 could {$what} shop 1's record");
                } catch (\App\Business\Support\ShopMismatch) {
                }
            }
        }
    }

    /** docs/BUSINESS_TOOLS_BUILD.md: every biz_ table has shop_id, first in every composite index. */
    public function test_shop_id_comes_first_in_every_composite_index(): void
    {
        $rows = DB::select("SELECT TABLE_NAME AS t, INDEX_NAME AS i, SEQ_IN_INDEX AS s, COLUMN_NAME AS c FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'biz\\_%' ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX");
        $indexes = [];
        foreach ($rows as $row) {
            $indexes[$row->t.'.'.$row->i][(int) $row->s] = $row->c;
        }
        $wrong = [];
        foreach ($indexes as $name => $columns) {
            if (count($columns) > 1 && $columns[1] !== 'shop_id') {
                $wrong[] = $name.' ('.implode(', ', $columns).')';
            }
        }
        $this->assertSame([], $wrong);
        $this->assertNotEmpty($indexes);
    }

    /**
     * Ways of writing that go round the models, and so round OfShop. Business tools code does not use
     * them; one that is truly needed is added to ALLOWED with the reason, and reviewed.
     */
    protected const ROUND_THE_MODELS = ['withoutGlobalScope', '->insert(', '->insertOrIgnore(', '->insertUsing(', '->insertOrIgnoreUsing(', '->insertGetId(', '->updateOrInsert(', '->upsert(', 'DB::table(', 'DB::statement(', 'DB::update(', 'DB::delete(', 'DB::insert(', 'DB::unprepared('];

    /** @var array<string, string> "file.php under app/|construct" => why it is safe there */
    protected const ALLOWED = [
        // Part 12: an invitation code names its shop only once looked up across shops; it reads the
        // link's id and shop, the other side's link id of a linked pair, and the public mark's count and
        // date. Reads only, never another shop's figures; everything after runs inside that shop's books.
        'Support/BusinessInvites.php|DB::table(' => 'reads biz_links ids, a count and a date across shops (trade connections)',
        // Part 11: which shops keep a person linked to this iruali account (shop and person ids only);
        // what they show is then read inside each shop's own books.
        'Support/BusinessAccounts.php|DB::table(' => 'reads biz_parties shop and person ids for one account (My Account)',
    ];

    /**
     * Business tools code: everything in app/Business, and every file in app/Support that reads or
     * writes a biz_ table (the few look-ups across shops live there, outside the models' shop scope).
     *
     * @return array<string, string> file under app/ => its code without comments
     */
    protected function businessCode(): array
    {
        $paths = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path('Business'), \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php') {
                $paths[] = $file->getPathname();
            }
        }
        $code = [];
        foreach (array_merge($paths, glob(app_path('Support').'/*.php') ?: []) as $path) {
            // Comments may name them; code may not
            $text = implode('', array_map(fn ($t) => is_array($t) ? (in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : $t[1]) : $t, token_get_all((string) file_get_contents($path))));
            $relative = ltrim(str_replace(app_path(), '', $path), '/');
            if (str_starts_with($relative, 'Business/') || preg_match('/[\'"]biz_/', $text) === 1) {
                $code[$relative] = $text;
            }
        }

        return $code;
    }

    public function test_business_code_never_writes_round_the_models(): void
    {
        $code = $this->businessCode();
        $this->assertArrayHasKey('Support/BusinessInvites.php', $code, 'the cross-shop look-ups in app/Support are checked too');
        $found = [];
        foreach ($code as $relative => $text) {
            foreach (self::ROUND_THE_MODELS as $construct) {
                if (str_contains($text, $construct) && ! isset(self::ALLOWED[$relative.'|'.$construct])) {
                    $found[] = $relative.' uses '.$construct;
                }
            }
        }
        $this->assertSame([], $found);
        // Nothing stays on the list once its use is gone
        foreach (array_keys(self::ALLOWED) as $key) {
            [$relative, $construct] = explode('|', $key, 2);
            $this->assertTrue(isset($code[$relative]) && str_contains($code[$relative], $construct), "ALLOWED names {$key}, which is no longer used: remove it.");
        }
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

        // The "quiet" saves and deletes skip model events, not these rules
        BusinessContext::for(2, function () use ($model, $mine) {
            $mine->setAttribute('name', 'taken quietly');
            $this->assertThrows(fn () => $mine->saveQuietly(), ShopMismatch::class);
            $this->assertThrows(fn () => $mine->deleteQuietly(), ShopMismatch::class);
            $this->assertThrows(fn () => $model::withoutEvents(fn () => $mine->delete()), ShopMismatch::class);
            $this->assertThrows(fn () => $model::withoutEvents(fn () => $model->newInstance(['name' => 'sneaky', 'shop_id' => 1])->save()), ShopMismatch::class);
            $this->assertThrows(fn () => $model->newInstance(['name' => 'sneaky', 'shop_id' => 1])->saveQuietly(), ShopMismatch::class);
        });
        BusinessContext::clear();
        $this->assertThrows(fn () => $mine->saveQuietly(), MissingShop::class);
        $this->assertSame(['Shop 1 fish', 'Shop 2 fish'], DB::table('biz_isolation_probe')->orderBy('id')->pluck('name')->all());
        $mine->setAttribute('name', 'Shop 1 fish');
        $mine->syncOriginal();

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

    public function test_the_business_middleware_and_feature_list_are_in_place(): void
    {
        $this->assertArrayHasKey('business', app('router')->getMiddleware());
        $this->assertSame(['people', 'stock', 'buying', 'selling', 'money', 'staff', 'processing', 'trips', 'connections'], array_keys(config('business.features')));
        // Every Seller Centre Business tools route runs behind the business middleware
        foreach (app('router')->getRoutes() as $route) {
            if (str_starts_with((string) $route->getName(), 'seller.business.')) {
                $this->assertTrue(collect($route->gatherMiddleware())->contains(fn ($m) => $m === 'business' || str_starts_with($m, 'business:')), $route->getName().' must use the business middleware');
            }
        }
    }
}
