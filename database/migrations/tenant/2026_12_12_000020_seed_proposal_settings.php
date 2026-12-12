<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The proposal settings (root docs/32 §2, §3, §5.3), edited in Settings >
 * Proposals: the number prefix, how long a new proposal is valid, the
 * payment terms it starts with, and its default terms in each language.
 *
 * The default terms are a starting point the business is expected to
 * rewrite: they are not legal advice, and say nothing a lawyer would have to
 * take back.
 */
return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        $now = now();

        foreach ($this->settings() as $setting) {
            $settings = DB::connection('tenant')->table('settings');

            if ($settings->where('key', $setting['key'])->exists()) {
                continue;
            }

            DB::connection('tenant')->table('settings')->insert([
                'id' => (string) Str::uuid(),
                ...$setting,
                'group' => 'proposals',
                'is_public' => false,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        DB::connection('tenant')->table('settings')->whereIn('key', array_column($this->settings(), 'key'))->delete();
    }

    /** @return array<int, array<string, mixed>> */
    private function settings(): array
    {
        return [
            [
                'key' => 'proposals.number_prefix',
                'value' => 'P',
                'type' => 'string',
                'label' => 'Proposal number prefix',
                'description' => 'Proposals are numbered <prefix>-<year>-<0001>.',
            ],
            [
                'key' => 'proposals.default_validity_days',
                'value' => '15',
                'type' => 'integer',
                'label' => 'Proposal validity (days)',
                'description' => 'How many days a new proposal is valid for.',
            ],
            [
                'key' => 'proposals.default_payment_terms',
                'value' => json_encode(['deposit_percent' => 30, 'deposit_due_days' => 7, 'instalments' => 0, 'balance_due_days_before' => 30]),
                'type' => 'json',
                'label' => 'Default payment terms',
                'description' => 'The deposit, instalments and balance a new proposal starts with.',
            ],
            [
                'key' => 'proposals.default_terms',
                'value' => json_encode([
                    'en' => "This proposal is valid until the date shown above. Accepting it confirms the booking of the space and dates it names and makes it a contract between the client and the business.\n\nPayments are due on the dates of the payment schedule. The deposit secures the date and is not refundable if the client cancels.\n\nThe final number of guests is confirmed no later than 15 days before the event, and the price follows it.",
                    'pt' => "Esta proposta é válida até à data indicada acima. Aceitá-la confirma a reserva do espaço e das datas que indica e torna-a um contrato entre o cliente e a empresa.\n\nOs pagamentos vencem nas datas do plano de pagamentos. O sinal garante a data e não é reembolsável se o cliente cancelar.\n\nO número final de convidados é confirmado até 15 dias antes do evento, e o preço acompanha-o.",
                    'es' => "Esta propuesta es válida hasta la fecha indicada arriba. Aceptarla confirma la reserva del espacio y las fechas que indica y la convierte en un contrato entre el cliente y la empresa.\n\nLos pagos vencen en las fechas del calendario de pagos. La señal garantiza la fecha y no es reembolsable si el cliente cancela.\n\nEl número final de invitados se confirma a más tardar 15 días antes del evento, y el precio lo sigue.",
                    'fr' => "Cette proposition est valable jusqu'à la date indiquée ci-dessus. L'accepter confirme la réservation de l'espace et des dates qu'elle indique et en fait un contrat entre le client et l'entreprise.\n\nLes paiements sont dus aux dates de l'échéancier. L'acompte garantit la date et n'est pas remboursable si le client annule.\n\nLe nombre définitif d'invités est confirmé au plus tard 15 jours avant l'événement, et le prix le suit.",
                ], JSON_UNESCAPED_UNICODE),
                'type' => 'json',
                'label' => 'Default proposal terms',
                'description' => 'The contract text a new proposal starts with, per language.',
            ],
        ];
    }
};
