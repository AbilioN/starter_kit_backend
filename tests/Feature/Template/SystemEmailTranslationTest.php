<?php

namespace Tests\Feature\Template;

use App\Application\Proposals\ProposalTemplates;
use App\Application\Reminders\ReminderTemplates;
use App\Application\UseCases\Template\RenderSystemTemplateUseCase;
use App\Models\Admin;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Template;
use Database\Seeders\AdminRolePermissionSeeder;
use Database\Seeders\AdminSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\SystemTemplateSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TenantTestCase;

/**
 * A language added to a system e-mail has to be SENT, not only saved.
 *
 * Until 2026-12-08 the editor saved it without the slot's key, and the
 * sender looks a slot up by key, so a Spanish welcome e-mail was written,
 * listed, and never used. And SystemTemplateSeeder gave its rows no group,
 * so on a newly provisioned tenant there was not even a group to join.
 */
class SystemEmailTranslationTest extends TenantTestCase
{
    private Admin $admin;

    public function setUp(): void
    {
        parent::setUp();
        $this->actingAsTenant();

        $this->seed(RoleSeeder::class);
        $this->seed(PermissionSeeder::class);
        $this->seed(AdminSeeder::class);
        $this->seed(AdminRolePermissionSeeder::class);

        $this->admin = Admin::factory()->create(['is_active' => true, 'is_super_admin' => false]);
        $role = Role::where('slug', 'admin')->first();
        $role->permissions()->sync(Permission::all()->pluck('id'));
        $this->admin->roles()->attach($role->id, [
            'assigned_at' => now(),
            'assigned_by' => Admin::where('is_super_admin', true)->first()->id,
        ]);
    }

    private function addLanguage(Template $of, string $locale, string $subject): \Illuminate\Testing\TestResponse
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.$this->admin->createToken('t')->plainTextToken])
            ->postJson('/api/admin/templates', [
                'name' => "{$of->name} (".strtoupper($locale).')',
                'type' => $of->type,
                'body_format' => $of->body_format,
                'subject' => $subject,
                'body' => '<p>'.$subject.'</p>',
                'locale' => $locale,
                'translation_group_id' => $of->translation_group_id,
            ]);
    }

    public function test_a_language_added_to_a_system_email_is_the_one_sent_in_that_language(): void
    {
        (new SystemTemplateSeeder)->run();
        $welcome = Template::where('key', 'welcome_email')->first();

        $this->addLanguage($welcome, 'es', 'Bienvenido')
            ->assertStatus(201)
            ->assertJsonPath('data.key', 'welcome_email');

        $sent = app(RenderSystemTemplateUseCase::class)->execute('welcome_email', preferredLocale: 'es');
        $this->assertSame('Bienvenido', $sent['subject']);

        // The English original is still what an English reader gets.
        $sent = app(RenderSystemTemplateUseCase::class)->execute('welcome_email', preferredLocale: 'en');
        $this->assertStringStartsWith('Welcome to', $sent['subject']);
    }

    public function test_a_language_added_to_an_ordinary_template_stays_ordinary(): void
    {
        $quote = Template::create([
            'locale' => 'en', 'translation_group_id' => (string) Str::uuid(), 'name' => 'Quote',
            'type' => 'html_email', 'body_format' => 'html', 'body' => '<p>Hi</p>', 'is_active' => true,
        ]);

        $this->addLanguage($quote, 'pt', 'Orçamento')
            ->assertStatus(201)
            ->assertJsonPath('data.key', null)
            ->assertJsonPath('data.translation_group_id', $quote->translation_group_id);
    }

    public function test_the_seeder_gives_each_system_email_a_language_and_a_group(): void
    {
        (new SystemTemplateSeeder)->run();

        // The system e-mails; the proposal and reminder slots come in four
        // languages (root docs/32 §3, docs/33 §5; tested where they are used).
        $rows = Template::whereNotNull('key')->whereNotIn('key', [...ProposalTemplates::KEYS, ...ReminderTemplates::keys()])->get();

        $this->assertCount(3, $rows);
        foreach ($rows as $row) {
            $this->assertSame('en', $row->locale, $row->key);
            $this->assertNotNull($row->translation_group_id, $row->key);
        }
        $this->assertCount(3, $rows->pluck('translation_group_id')->unique());
    }

    public function test_seeding_again_keeps_the_tenants_text_and_every_translation(): void
    {
        (new SystemTemplateSeeder)->run();
        $welcome = Template::where('key', 'welcome_email')->first();
        $welcome->update(['subject' => 'Bem-vindo à {company}', 'body' => '<p>Texto nosso</p>']);
        $this->addLanguage($welcome, 'es', 'Bienvenido')->assertStatus(201);

        (new SystemTemplateSeeder)->run();

        $this->assertSame(4, Template::whereNotNull('key')->whereNotIn('key', [...ProposalTemplates::KEYS, ...ReminderTemplates::keys()])->count());
        $this->assertSame('Bem-vindo à {company}', $welcome->fresh()->subject);
        $this->assertSame('<p>Texto nosso</p>', $welcome->fresh()->body);
        $this->assertSame('Bienvenido', Template::where('key', 'welcome_email')->where('locale', 'es')->value('subject'));
    }

    public function test_the_migration_repairs_what_was_saved_before_the_fix(): void
    {
        $group = (string) Str::uuid();
        $row = fn (array $attributes) => DB::connection('tenant')->table('templates')->insert([
            'id' => (string) Str::uuid(), 'type' => 'html_email', 'body_format' => 'html',
            'body' => '<p>x</p>', 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ...$attributes,
        ]);

        // A slot with a translation that lost its key.
        $row(['key' => 'welcome_email', 'locale' => 'pt', 'translation_group_id' => $group, 'name' => 'Welcome']);
        $row(['key' => null, 'locale' => 'es', 'translation_group_id' => $group, 'name' => 'Welcome (ES)']);
        // A slot the seeder wrote on a tenant provisioned after 2026-08-25.
        $row(['key' => 'password_reset_email', 'locale' => null, 'translation_group_id' => null, 'name' => 'Reset']);
        // An ordinary template in another group keeps no key.
        $row(['key' => null, 'locale' => 'es', 'translation_group_id' => (string) Str::uuid(), 'name' => 'Quote']);

        (require database_path('migrations/tenant/2026_12_09_000003_link_system_email_translations.php'))->up();

        $this->assertSame('welcome_email', Template::where('name', 'Welcome (ES)')->value('key'));
        $this->assertNull(Template::where('name', 'Quote')->value('key'));

        $reset = Template::where('key', 'password_reset_email')->first();
        $this->assertSame('en', $reset->locale);
        $this->assertNotNull($reset->translation_group_id);

        $sent = app(RenderSystemTemplateUseCase::class)->execute('welcome_email', preferredLocale: 'es');
        $this->assertSame('Welcome (ES)', $sent['subject']);
    }
}
