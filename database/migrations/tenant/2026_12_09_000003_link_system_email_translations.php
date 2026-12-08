<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Repairs the system e-mails that two bugs left unsendable or unlinkable.
 *
 * 1. A language added to a system e-mail in the editor was saved without the
 *    group's `key`. RenderSystemTemplateUseCase looks a slot up by key, so
 *    the translation was never sent. CreateTemplateUseCase now copies the
 *    key; this gives it to the rows already written.
 *
 * 2. SystemTemplateSeeder created its rows with no locale and no translation
 *    group, for every tenant provisioned after templates gained languages
 *    (2026-08-25). A language added to one of those had no group to join.
 *    The seeder now sets both; this sets them on the rows it already made.
 *    A language added to such a row before today started a group of its
 *    own, and nothing in the row says which slot it was meant for, so it is
 *    left as an ordinary template: open it, copy the text into a new
 *    language of the system e-mail, and delete it.
 *
 * Each change is skipped when it would collide with a unique index
 * (key + locale, or group + locale) rather than failing the whole migration:
 * a row it skips keeps working exactly as it did before.
 *
 * No down(): it only fills in values that were missing, and putting the
 * NULLs back would break the e-mails again.
 */
return new class extends Migration
{
    protected $connection = 'tenant';

    /** The language SystemTemplateSeeder's texts are written in. */
    private const SEEDED_LOCALE = 'en';

    public function up(): void
    {
        $templates = DB::connection('tenant')->table('templates');

        // (2) Every row belongs to a group, as every row the repository
        // creates does. A fresh group cannot collide with anything.
        foreach ((clone $templates)->whereNull('translation_group_id')->pluck('id') as $id) {
            (clone $templates)->where('id', $id)->update(['translation_group_id' => (string) Str::uuid()]);
        }

        // (2) A system row with no locale was made by the seeder, in English.
        foreach ((clone $templates)->whereNotNull('key')->whereNull('locale')->get() as $row) {
            if ($this->taken($row->key, $row->translation_group_id, self::SEEDED_LOCALE)) {
                continue;
            }

            (clone $templates)->where('id', $row->id)->update(['locale' => self::SEEDED_LOCALE]);
        }

        // (1) A row with no key whose group has one is a language of that
        // system e-mail.
        $keysByGroup = (clone $templates)->whereNotNull('key')
            ->pluck('key', 'translation_group_id');

        foreach ((clone $templates)->whereNull('key')->whereNotNull('locale')
            ->whereIn('translation_group_id', $keysByGroup->keys())->get() as $row) {
            $key = $keysByGroup[$row->translation_group_id];

            if ($this->taken($key, null, $row->locale)) {
                continue;
            }

            (clone $templates)->where('id', $row->id)->update(['key' => $key]);
        }
    }

    public function down(): void {}

    private function taken(string $key, ?string $groupId, string $locale): bool
    {
        $templates = DB::connection('tenant')->table('templates')->where('locale', $locale);

        if ((clone $templates)->where('key', $key)->exists()) {
            return true;
        }

        return $groupId !== null
            && (clone $templates)->where('translation_group_id', $groupId)->exists();
    }
};
