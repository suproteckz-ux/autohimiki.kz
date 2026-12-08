<?php

namespace Tests\Feature;

use App\Filament\Pages\OzonDashboard;
use App\Models\User;
use App\Services\Ozon\OzonAdminSettings;
use App\Services\Ozon\OzonClient;
use Filament\Facades\Filament;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\TestCase;

class OzonDashboardCategoryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->string('role');
            $table->rememberToken();
            $table->timestamps();
        });
        (require database_path('migrations/2025_01_013_create_settings_table.php'))->up();
        $this->actingAs(User::create(['name' => 'Admin', 'email' => 'a@test.test', 'password' => 'pw', 'role' => 'admin']));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        config(['ozon.client_id' => 'test-client-id', 'ozon.api_key' => 'secret-test-key',
            'ozon.timeout' => 30, 'ozon.backoff_ms' => 0, 'ozon.enabled' => false]);
        Http::preventStrayRequests();
    }

    /** Full-tree response with 2 active type leaves and 1 disabled, plus parent-ID inheritance case. */
    private function mockTree(): array
    {
        return [
            'result' => [
                [
                    'description_category_id' => 17028752,
                    'category_name' => 'Автохимия и автокосметика',
                    'disabled' => false,
                    'type_id' => 0,
                    'children' => [
                        [
                            // Leaf with its own description_category_id and category_name.
                            'description_category_id' => 200001176,
                            'category_name' => 'Очистители салона',
                            'disabled' => false,
                            'type_id' => 97176,
                            'type_name' => 'Очистители салона',
                            'children' => [],
                        ],
                        [
                            // Leaf without description_category_id or category_name — both inherited from parent.
                            'disabled' => false,
                            'type_id' => 97177,
                            'type_name' => 'Другой',
                            'children' => [],
                        ],
                        [
                            // Disabled leaf — must be excluded.
                            'description_category_id' => 200001178,
                            'category_name' => 'Отключённый',
                            'disabled' => true,
                            'type_id' => 97178,
                            'type_name' => 'Отключён',
                            'children' => [],
                        ],
                    ],
                ],
            ],
        ];
    }

    private function fakeTree(): void
    {
        Http::fake(['*/v1/description-category/tree' => Http::response($this->mockTree())]);
    }

    // ── 1. both modes are visible ────────────────────────────────────────────

    public function test_dashboard_shows_both_category_modes(): void
    {
        Livewire::test(OzonDashboard::class)
            ->assertSee('Выбрать из Ozon')
            ->assertSee('Ввести вручную');
    }

    // ── 2. categoryTree called exactly once on loadCategoryOptions ───────────

    public function test_category_tree_called_once_on_load_category_options(): void
    {
        $this->fakeTree();

        Livewire::test(OzonDashboard::class)->call('loadCategoryOptions');

        Http::assertSentCount(1);
    }

    // ── 3. tree not stored in database ───────────────────────────────────────

    public function test_category_tree_not_stored_in_database(): void
    {
        $this->fakeTree();

        Livewire::test(OzonDashboard::class)->call('loadCategoryOptions');

        $this->assertFalse(Schema::hasTable('ozon_taxonomy_nodes'));
        $settings = app(OzonAdminSettings::class)->read();
        $this->assertArrayNotHasKey('category_tree', $settings);
        $this->assertArrayNotHasKey('taxonomy_nodes', $settings);
    }

    // ── 4. leaf with type_id > 0 becomes an option pair ─────────────────────

    public function test_type_leaf_becomes_option_pair(): void
    {
        $this->fakeTree();

        $pairs = app(OzonClient::class)->categoryTypePairs();

        $this->assertArrayHasKey('200001176|97176', $pairs);
    }

    // ── 5. leaf without description_category_id inherits from parent ─────────

    public function test_type_leaf_inherits_parent_description_category_id(): void
    {
        $this->fakeTree();

        $pairs = app(OzonClient::class)->categoryTypePairs();

        $this->assertArrayHasKey('17028752|97177', $pairs);
    }

    // ── 6. label is category_name — type_name ────────────────────────────────

    public function test_pair_label_is_category_name_dash_type_name(): void
    {
        $this->fakeTree();

        $pairs = app(OzonClient::class)->categoryTypePairs();

        $this->assertSame('Очистители салона — Очистители салона', $pairs['200001176|97176']);
        $this->assertSame('Автохимия и автокосметика — Другой', $pairs['17028752|97177']);
    }

    // ── 7. option value format is description_category_id|type_id ────────────

    public function test_option_value_format_is_category_id_pipe_type_id(): void
    {
        $this->fakeTree();

        $pairs = app(OzonClient::class)->categoryTypePairs();

        foreach (array_keys($pairs) as $key) {
            $parts = explode('|', $key, 2);
            $this->assertCount(2, $parts, "Option key '{$key}' must be 'catId|typeId'");
            $this->assertGreaterThan(0, (int) $parts[0]);
            $this->assertGreaterThan(0, (int) $parts[1]);
        }
    }

    // ── 8. searchable Select label visible in taxonomy mode ──────────────────

    public function test_category_type_select_label_visible_in_taxonomy_mode(): void
    {
        Livewire::test(OzonDashboard::class)
            ->set('categoryFormState.taxonomyMode', 'taxonomy')
            ->assertSee('Категория и тип Ozon');
    }

    // ── 9. manual mode shows description_category_id and type_id inputs ──────

    public function test_manual_mode_shows_id_inputs(): void
    {
        Livewire::test(OzonDashboard::class)
            ->set('categoryFormState.taxonomyMode', 'manual')
            ->assertSee('description_category_id')
            ->assertSee('type_id');
    }

    // ── 10. taxonomy selection saves only description_category_id + type_id ──

    public function test_taxonomy_selection_saves_only_category_and_type_id(): void
    {
        $this->fakeTree();

        Livewire::test(OzonDashboard::class)
            ->call('loadCategoryOptions')
            ->set('categoryFormState.taxonomyMode', 'taxonomy')
            ->set('categoryFormState.categoryTypeKey', '200001176|97176')
            ->call('saveCategory');

        $settings = app(OzonAdminSettings::class)->read();
        $this->assertSame(200001176, $settings['description_category_id']);
        $this->assertSame(97176, $settings['type_id']);
        $this->assertArrayNotHasKey('category_tree', $settings);
        $this->assertArrayNotHasKey('taxonomy', $settings);
    }

    // ── 11. API error does not crash the page ────────────────────────────────

    public function test_api_error_does_not_crash_dashboard(): void
    {
        Http::fake(['*/v1/description-category/tree' => Http::response(null, 500)]);

        Livewire::test(OzonDashboard::class)
            ->call('loadCategoryOptions')
            ->assertSet('categoryTypeOptions', [])
            ->assertSee('Выбрать из Ozon');
    }

    // ── 12. secrets not in rendered output ───────────────────────────────────

    public function test_secrets_not_in_rendered_output_after_load(): void
    {
        $this->fakeTree();

        Livewire::test(OzonDashboard::class)
            ->call('loadCategoryOptions')
            ->assertDontSee('secret-test-key')
            ->assertDontSee('test-client-id');
    }

    // ── 13. no taxonomy tables created ───────────────────────────────────────

    public function test_taxonomy_tables_not_created_after_full_flow(): void
    {
        $this->fakeTree();

        Livewire::test(OzonDashboard::class)
            ->call('loadCategoryOptions')
            ->set('categoryFormState.taxonomyMode', 'taxonomy')
            ->set('categoryFormState.categoryTypeKey', '200001176|97176')
            ->call('saveCategory');

        $this->assertFalse(Schema::hasTable('ozon_taxonomy_nodes'));
        $this->assertFalse(Schema::hasTable('ozon_category_tree'));
        $this->assertFalse(Schema::hasTable('ozon_taxonomy_types'));
    }
}
