<?php

namespace App\Domain\AgentActions;

use Illuminate\Validation\ValidationException;

/**
 * A write the AI may PROPOSE and only a person may PERFORM.
 *
 * The writing tool the model calls (an AgentToolInterface marked mutating)
 * stores a proposal; this is the other half, run when the person clicks
 * Confirm on the card. Splitting it this way is the whole safety model: the
 * model's output never reaches the database by itself, and what the person
 * confirms is exactly what was shown to them.
 */
interface AgentActionInterface
{
    /** The tool name the proposal was made through, e.g. `create_admin`. */
    public function name(): string;

    /**
     * `create`, `update` or `delete`. An update or a delete cannot be undone:
     * the card says so, and confirming it requires the person to acknowledge
     * that (`acknowledge_irreversible`), checked server-side.
     */
    public function effect(): string;

    /**
     * RBAC slugs the confirming person must hold for THIS proposal. Checked
     * again at confirmation, because a role can change between the proposal
     * and the click.
     *
     * @return list<string>
     */
    public function requiredPermissions(array $arguments): array;

    /**
     * Values the person types into the card and the model never sees, such
     * as a new admin's password.
     *
     * @return list<array{key: string, kind: string}>
     */
    public function secretFields(): array;

    /**
     * Validates the secrets, and re-checks what may have changed since the
     * proposal (an email taken in the meantime).
     *
     * @throws ValidationException
     */
    public function validateConfirmation(array $arguments, array $secrets): void;

    /**
     * Performs the write on behalf of $actorId.
     *
     * @return array{id?: string, label: string, link?: string}
     */
    public function perform(array $arguments, array $secrets, string $actorId): array;

    /**
     * The card's lines, in the current locale. Rendered when the card is
     * read, so each person sees it in their own language.
     *
     * @return list<array{label: string, value: string}>
     */
    public function summarize(array $arguments): array;

    public function supportsPreview(array $arguments): bool;

    /** The document this would create, as PDF bytes; null when there is nothing to preview. */
    public function preview(array $arguments): ?string;
}
