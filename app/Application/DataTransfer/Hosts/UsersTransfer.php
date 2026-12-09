<?php

namespace App\Application\DataTransfer\Hosts;

use App\Application\DataTransfer\ImportContext;
use App\Application\DataTransfer\InvalidCell;
use App\Application\DataTransfer\RowOutcome;
use App\Application\DataTransfer\TransferHostInterface;
use App\Application\UseCases\Tenant\EnforcePlanLimitUseCase;
use App\Domain\ValueObjects\ListQuery;
use App\Models\Admin;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * The tenant's end users — "how customers arrive" in the literal sense.
 *
 * Three decisions specific to this host:
 *
 *  - **Nobody is e-mailed.** An import of 34,000 patients must not send
 *    34,000 messages the tenant did not write. Users are created verified,
 *    exactly as CreateUserUseCase does when an administrator types one in —
 *    the administrator vouches for the address — and with a password nobody
 *    knows; they choose one through "forgot password" when they first come.
 *  - **One bcrypt per chunk, not per row.** A hash costs ~70 ms; per row, a
 *    50,000-row file would spend an hour hashing secrets that are thrown
 *    away. The secret behind the hash is random and never stored or shown,
 *    so sharing one hash across a chunk lets nobody in.
 *  - **The plan's user cap is the same one every other door enforces**, row
 *    by row: two doors into one table with one cap between them was the
 *    rule, and an import is the third door.
 */
final class UsersTransfer implements TransferHostInterface
{
    public function __construct(private EnforcePlanLimitUseCase $planLimit) {}

    public function key(): string
    {
        return 'users';
    }

    public function importPermission(): string
    {
        return 'user-create';
    }

    public function undoPermission(): string
    {
        return 'user-delete';
    }

    public function exportPermission(): string
    {
        return 'user-read';
    }

    public function featureFlag(): ?string
    {
        return null;
    }

    public function importTargets(): array
    {
        return [
            ['key' => 'name', 'type' => 'text', 'required' => true],
            ['key' => 'email', 'type' => 'email', 'required' => true],
            ['key' => 'locale', 'type' => 'locale', 'required' => false],
        ];
    }

    public function defaultChoices(): array
    {
        return [];
    }

    public function prepare(array $rows, ImportContext $context): void
    {
        $emails = [];

        foreach ($rows as $row) {
            $email = $context->parser->text($row['email'] ?? null);

            if ($email !== null) {
                $emails[] = mb_strtolower($email);
            }
        }

        // withTrashed: the unique index on `email` includes deleted users, so
        // a soft-deleted address is as taken as a live one.
        $context->lookups['existing'] = $emails === [] ? [] : array_flip(array_map(
            'mb_strtolower',
            User::withTrashed()->whereIn(DB::raw('LOWER(email)'), array_unique($emails))->pluck('email')->all(),
        ));

        $context->lookups['password'] ??= Hash::make(Str::random(64));
    }

    public function evaluate(array $values, ImportContext $context): RowOutcome
    {
        $errors = [];
        $parser = $context->parser;

        $name = $parser->text($values['name'] ?? null);
        $email = $parser->text($values['email'] ?? null);

        if ($name === null) {
            $errors[] = $this->required('name');
        } elseif (mb_strlen($name) > 255) {
            $errors[] = __('data-transfer.errors.too_long', ['field' => $this->label('name'), 'max' => 255]);
        }

        $key = null;

        if ($email === null) {
            $errors[] = $this->required('email');
        } elseif (mb_strlen($email) > 255 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $errors[] = __('data-transfer.errors.invalid_email', ['value' => $email]);
        } else {
            $key = mb_strtolower($email);

            if (isset($context->lookups['existing'][$key])) {
                $errors[] = __('data-transfer.errors.email_taken', ['value' => $email]);
            }
        }

        $locale = null;
        $rawLocale = $parser->text($values['locale'] ?? null);

        if ($rawLocale !== null) {
            // "pt-BR", "pt_BR" and "PT" all mean the one Portuguese we speak.
            $candidate = strtolower(substr(str_replace('_', '-', $rawLocale), 0, 2));

            if (in_array($candidate, config('app.available_locales', []), true)) {
                $locale = $candidate;
            } else {
                $errors[] = __('data-transfer.errors.invalid_locale', [
                    'value' => $rawLocale,
                    'allowed' => implode(', ', config('app.available_locales', [])),
                ]);
            }
        }

        return new RowOutcome(
            attributes: ['name' => $name, 'email' => $email, 'locale' => $locale],
            errors: $errors,
            matchKey: $key,
        );
    }

    public function make(array $attributes, ImportContext $context): Model
    {
        $this->planLimit->execute('max_users', fn () => User::count());

        $user = new User;
        $user->forceFill([
            'name' => $attributes['name'],
            'email' => $attributes['email'],
            'locale' => $attributes['locale'],
            'password' => $context->lookups['password'],
            'email_verified_at' => now(),
        ]);

        return $user;
    }

    /**
     * Deleted for good, not soft-deleted — and only if untouched.
     *
     * Soft deletion would keep every address in the unique index, so the
     * corrected file the person imports next would fail on every row: the
     * one thing undo is for. That is safe only for a user nobody has done
     * anything with, so a user who has signed in, holds a session, is in a
     * conversation or was edited after the import is KEPT, and reported.
     */
    public function undo(array $recordIds, \DateTimeInterface $importedAt): array
    {
        $outcome = array_fill_keys($recordIds, 'gone');

        $users = User::withTrashed()->whereIn('id', $recordIds)->get();

        $withTokens = array_flip(DB::table('personal_access_tokens')
            ->where('tokenable_type', User::class)
            ->whereIn('tokenable_id', $recordIds)
            ->pluck('tokenable_id')->map(fn ($id) => (string) $id)->all());

        $inChats = array_flip(DB::table('chat_user')
            ->where('user_type', 'user')
            ->whereIn('user_id', $recordIds)
            ->pluck('user_id')->map(fn ($id) => (string) $id)->all());

        foreach ($users as $user) {
            $id = (string) $user->id;

            $touched = $user->last_seen_at !== null
                || isset($withTokens[$id])
                || isset($inChats[$id])
                || $user->updated_at?->greaterThan($importedAt);

            if ($touched) {
                $outcome[$id] = 'kept';

                continue;
            }

            $user->forceDelete();
            $outcome[$id] = 'removed';
        }

        return $outcome;
    }

    public function planCapacity(): ?array
    {
        $limit = \App\Helpers\Settings::get('limits.max_users');

        return $limit === null ? null : ['limit' => (int) $limit, 'current' => User::count()];
    }

    public function exportColumns(): array
    {
        return ['name', 'email', 'locale', 'email_verified_at', 'last_seen_at', 'created_at', 'id'];
    }

    public function exportFilterRules(): array
    {
        return [
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'verified' => ['sometimes', 'nullable', 'boolean'],
        ];
    }

    public function exportQuery(array $filters, Admin $admin): Builder
    {
        $pattern = (new ListQuery(search: $filters['search'] ?? null))->containsPattern();
        $verified = $filters['verified'] ?? null;

        return User::query()
            ->when($pattern, fn ($q) => $q->where(fn ($w) => $w
                ->whereRaw(ListQuery::likeClause('name'), [$pattern])
                ->orWhereRaw(ListQuery::likeClause('email'), [$pattern])))
            ->when($verified === true, fn ($q) => $q->whereNotNull('email_verified_at'))
            ->when($verified === false, fn ($q) => $q->whereNull('email_verified_at'));
    }

    public function exportSortColumn(): string
    {
        return 'created_at';
    }

    public function exportValue(Model $record, string $column, string $locale): mixed
    {
        return match ($column) {
            'email_verified_at', 'last_seen_at', 'created_at' => $record->getAttribute($column)?->format('Y-m-d H:i'),
            default => $record->getAttribute($column),
        };
    }

    private function required(string $target): string
    {
        return __('data-transfer.errors.required', ['field' => $this->label($target)]);
    }

    private function label(string $target): string
    {
        return __("data-transfer.targets.users.{$target}");
    }
}
