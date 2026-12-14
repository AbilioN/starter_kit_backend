<?php

namespace App\Application\Reminders;

/**
 * The reminders (root docs/33 §2). The value is what the ledger stores, and
 * also names the setting that governs it: a "before" kind's lead time
 * (`<kind>_days` / `<kind>_hours`), an "after" kind's switch (`<kind>`).
 */
final class ReminderKinds
{
    public const CUSTOMER_PROPOSAL_EXPIRING = 'customer.proposal_expiring';

    public const CUSTOMER_MENU_CLOSING = 'customer.menu_closing';

    public const CUSTOMER_CHARGE_DUE = 'customer.charge_due';

    public const CUSTOMER_CHARGE_OVERDUE = 'customer.charge_overdue';

    public const STAFF_HOLD_EXPIRING = 'staff.hold_expiring';

    public const STAFF_HOLD_LAPSED = 'staff.hold_lapsed';

    public const STAFF_PROPOSAL_EXPIRED = 'staff.proposal_expired';

    public const STAFF_CHARGE_OVERDUE = 'staff.charge_overdue';

    /** In the order a run reports them. */
    public const ALL = [
        self::CUSTOMER_PROPOSAL_EXPIRING,
        self::CUSTOMER_MENU_CLOSING,
        self::CUSTOMER_CHARGE_DUE,
        self::CUSTOMER_CHARGE_OVERDUE,
        self::STAFF_HOLD_EXPIRING,
        self::STAFF_HOLD_LAPSED,
        self::STAFF_PROPOSAL_EXPIRED,
        self::STAFF_CHARGE_OVERDUE,
    ];

    /** The customer e-mail template of each customer kind (root docs/33 §5). */
    public const TEMPLATES = [
        self::CUSTOMER_PROPOSAL_EXPIRING => 'reminder_proposal_expiring',
        self::CUSTOMER_MENU_CLOSING => 'reminder_menu_closing',
        self::CUSTOMER_CHARGE_DUE => 'reminder_charge_due',
        self::CUSTOMER_CHARGE_OVERDUE => 'reminder_charge_overdue',
    ];
}
