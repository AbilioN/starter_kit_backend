<?php

namespace App\Application\DataTransfer;

use App\Application\DataTransfer\Hosts\AppointmentsTransfer;
use App\Application\DataTransfer\Hosts\ContactsTransfer;
use App\Application\DataTransfer\Hosts\UsersTransfer;
use InvalidArgumentException;

/**
 * Every entity that can be imported into or exported from — listed, not
 * discovered. Adding one is a class and a line here, reviewed in a diff.
 */
class TransferHostRegistry
{
    /** @var array<string, TransferHostInterface> */
    private array $hosts;

    public function __construct(AppointmentsTransfer $appointments, UsersTransfer $users, ContactsTransfer $contacts)
    {
        foreach ([$appointments, $users, $contacts] as $host) {
            $this->hosts[$host->key()] = $host;
        }
    }

    public function get(string $key): ?TransferHostInterface
    {
        return $this->hosts[$key] ?? null;
    }

    public function require(string $key): TransferHostInterface
    {
        return $this->hosts[$key] ?? throw new InvalidArgumentException("Unknown transfer host '{$key}'.");
    }

    /** @return array<int, string> */
    public function keys(): array
    {
        return array_keys($this->hosts);
    }
}
