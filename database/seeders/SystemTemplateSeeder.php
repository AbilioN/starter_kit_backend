<?php

namespace Database\Seeders;

use App\Application\Proposals\ProposalTemplates;
use App\Application\Reminders\ReminderTemplates;
use App\Models\Template;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * Seeds the well-known system-email template slots (see RenderSystemTemplateUseCase
 * and the `key` column's docblock in its migration) every tenant needs so
 * WelcomeNotification/PasswordResetNotification/PasswordChangedNotification
 * always have something to render. Content here is just a starting point —
 * a tenant customizes it afterward through the normal Templates UI, editing
 * body/subject like any other template. {company} resolves to the tenant's
 * own name automatically (PlaceholderResolverService); {prompt:...} values
 * are supplied fresh by the caller on each send (recipient name, a
 * one-time reset URL — never persisted).
 *
 * Safe to run again on an already-seeded tenant: it creates a slot only when
 * no row has its key yet, and never touches one that exists. Used both at
 * provisioning (ProvisionTenantUseCase) and to backfill tenants provisioned
 * before a slot existed (`tenant:seed-system-templates`).
 */
class SystemTemplateSeeder extends Seeder
{
    /**
     * The language the texts below are written in. A row's locale says which
     * language its body is in, so this is a fact about the text, not a
     * setting: the tenant's default may be Portuguese, and these are still
     * English until someone translates them.
     */
    private const LOCALE = 'en';

    public function run(): void
    {
        $this->seedSlot('welcome_email', [
            'name' => 'Welcome Email',
            'type' => 'html_email',
            'body_format' => 'html',
            'subject' => 'Welcome to {company}!',
            'description' => 'Sent when a new account is created.',
            'is_active' => true,
            'body' => <<<'HTML'
                <p>Hello, {prompt:name}!</p>
                <p>Your account on {company} has been created successfully.</p>
                <p><a href="{prompt:action_url}">Access the platform</a></p>
                <p>If you have any questions, feel free to reach out.</p>
                HTML,
        ]);

        $this->seedSlot('password_reset_email', [
            'name' => 'Password Reset Email',
            'type' => 'html_email',
            'body_format' => 'html',
            'subject' => 'Reset Your {company} Password',
            'description' => 'Sent when a password reset is requested.',
            'is_active' => true,
            'body' => <<<'HTML'
                <p>Hello!</p>
                <p>You are receiving this email because we received a password reset request for your {company} account.</p>
                <p><a href="{prompt:reset_url}">Reset Password</a></p>
                <p>This password reset link will expire in 60 minutes.</p>
                <p>If you did not request a password reset, no further action is required.</p>
                HTML,
        ]);

        $this->seedSlot('password_changed_email', [
            'name' => 'Password Changed Email',
            'type' => 'html_email',
            'body_format' => 'html',
            'subject' => 'Your {company} Password Was Changed',
            'description' => 'Sent after a password change.',
            'is_active' => true,
            'body' => <<<'HTML'
                <p>Your {company} account password was changed successfully.</p>
                <p>If you did not make this change, please contact support immediately.</p>
                HTML,
        ]);

        $this->seedProposalSlots();
        $this->seedReminderSlots();
    }

    /**
     * The proposal slots (root docs/32 §3, §4): the PDF and the two e-mails
     * to the person, written in every language the product speaks, so a
     * proposal reads in its client's language from the first day. One
     * translation group per slot, as the editor makes them.
     */
    private function seedProposalSlots(): void
    {
        $slots = [
            ProposalTemplates::DOCUMENT => ['type' => 'pdf', 'text' => fn (string $l) => ProposalTemplates::document($l)],
            ProposalTemplates::SENT => ['type' => 'html_email', 'text' => fn (string $l) => ProposalTemplates::sentEmail($l)],
            ProposalTemplates::ACCEPTED => ['type' => 'html_email', 'text' => fn (string $l) => ProposalTemplates::acceptedEmail($l)],
        ];

        foreach ($slots as $key => $slot) {
            if (Template::where('key', $key)->exists()) {
                continue;
            }

            $group = (string) Str::uuid();

            foreach (ProposalTemplates::LOCALES as $locale) {
                $text = ($slot['text'])($locale);

                Template::create([
                    'key' => $key,
                    'locale' => $locale,
                    'translation_group_id' => $group,
                    'name' => $text['name'],
                    'type' => $slot['type'],
                    'body_format' => 'html',
                    'subject' => $text['subject'],
                    'description' => $text['description'],
                    'is_active' => true,
                    'body' => $text['body'],
                ]);
            }
        }
    }

    /**
     * The customer reminder slots (root docs/33 §5), in every language the
     * product speaks, one translation group per slot, as the proposal slots.
     */
    private function seedReminderSlots(): void
    {
        foreach (ReminderTemplates::keys() as $key) {
            if (Template::where('key', $key)->exists()) {
                continue;
            }

            $group = (string) Str::uuid();

            foreach (ReminderTemplates::LOCALES as $locale) {
                $text = ReminderTemplates::text($key, $locale);

                Template::create([
                    'key' => $key,
                    'locale' => $locale,
                    'translation_group_id' => $group,
                    'name' => $text['name'],
                    'type' => 'html_email',
                    'body_format' => 'html',
                    'subject' => $text['subject'],
                    'description' => $text['description'],
                    'is_active' => true,
                    'body' => $text['body'],
                ]);
            }
        }
    }

    /**
     * Creates a slot only when no row has its key.
     *
     * It used to update by key, which did two kinds of damage on a second
     * run: it put these default texts back over what the tenant had written,
     * and once a slot has several languages, "the row with this key" is
     * whichever one the database returns first, so it could write English
     * into the Spanish translation.
     *
     * A new row gets its own translation group, like every row the
     * repository creates. Without one, a language added later in the editor
     * has no group to join and never becomes part of the slot.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function seedSlot(string $key, array $attributes): void
    {
        if (Template::where('key', $key)->exists()) {
            return;
        }

        Template::create([
            ...$attributes,
            'key' => $key,
            'locale' => self::LOCALE,
            'translation_group_id' => (string) Str::uuid(),
        ]);
    }
}
