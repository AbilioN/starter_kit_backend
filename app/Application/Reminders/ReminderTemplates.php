<?php

namespace App\Application\Reminders;

/**
 * The starting texts of the four customer reminder templates (root docs/33
 * §5), one per language. SystemTemplateSeeder writes them into every tenant,
 * where the business edits them in Settings > Templates;
 * SystemEmailDefaults falls back to the English ones when a tenant has none.
 *
 * The values are escaped by the sender; these bodies hold none of their own.
 */
final class ReminderTemplates
{
    public const LOCALES = ['en', 'pt', 'es', 'fr'];

    /** @return array{name: string, description: string, subject: string, body: string}|null */
    public static function text(string $key, string $locale): ?array
    {
        $texts = self::TEXTS[$key] ?? null;

        return $texts === null ? null : ($texts[$locale] ?? $texts['en']);
    }

    /** @return array<int, string> */
    public static function keys(): array
    {
        return array_keys(self::TEXTS);
    }

    private const TEXTS = [
        'reminder_proposal_expiring' => [
            'en' => [
                'name' => 'Proposal expiring', 'description' => 'Sent to the person a few days before a proposal they have not answered expires.',
                'subject' => 'Your proposal from {company} expires on {prompt:valid_until}',
                'body' => '<p>Hello, {prompt:name}!</p><p>The proposal <strong>{prompt:proposal_title}</strong> ({prompt:proposal_number}), for {prompt:total}, is valid until {prompt:valid_until}. After that date it can no longer be accepted.</p><p><a href="{prompt:action_url}">Read it and answer in the portal</a></p>',
            ],
            'pt' => [
                'name' => 'Proposta a expirar', 'description' => 'Enviado à pessoa alguns dias antes de expirar uma proposta a que ainda não respondeu.',
                'subject' => 'A sua proposta de {company} expira a {prompt:valid_until}',
                'body' => '<p>Olá, {prompt:name}!</p><p>A proposta <strong>{prompt:proposal_title}</strong> ({prompt:proposal_number}), no valor de {prompt:total}, é válida até {prompt:valid_until}. Depois dessa data já não pode ser aceite.</p><p><a href="{prompt:action_url}">Leia-a e responda no portal</a></p>',
            ],
            'es' => [
                'name' => 'Propuesta a punto de caducar', 'description' => 'Se envía a la persona unos días antes de que caduque una propuesta que aún no ha respondido.',
                'subject' => 'Su propuesta de {company} caduca el {prompt:valid_until}',
                'body' => '<p>¡Hola, {prompt:name}!</p><p>La propuesta <strong>{prompt:proposal_title}</strong> ({prompt:proposal_number}), por {prompt:total}, es válida hasta el {prompt:valid_until}. Después de esa fecha ya no podrá aceptarse.</p><p><a href="{prompt:action_url}">Léala y responda en el portal</a></p>',
            ],
            'fr' => [
                'name' => 'Proposition bientôt expirée', 'description' => 'Envoyé à la personne quelques jours avant l’expiration d’une proposition à laquelle elle n’a pas répondu.',
                'subject' => 'Votre proposition de {company} expire le {prompt:valid_until}',
                'body' => '<p>Bonjour {prompt:name},</p><p>La proposition <strong>{prompt:proposal_title}</strong> ({prompt:proposal_number}), pour {prompt:total}, est valable jusqu’au {prompt:valid_until}. Après cette date, elle ne pourra plus être acceptée.</p><p><a href="{prompt:action_url}">La lire et répondre dans le portail</a></p>',
            ],
        ],
        'reminder_menu_closing' => [
            'en' => [
                'name' => 'Menu choice closing', 'description' => 'Sent to the client before the menu choice for their event closes.',
                'subject' => 'Choose your menu for {prompt:event} by {prompt:closes_on}',
                'body' => '<p>Hello, {prompt:name}!</p><p>The menu choice for <strong>{prompt:event}</strong> ({prompt:event_date}) closes on {prompt:closes_on}. Choose the menu and send it to {company} for approval before then.</p><p><a href="{prompt:action_url}">Choose the menu in the portal</a></p>',
            ],
            'pt' => [
                'name' => 'Escolha do menu a fechar', 'description' => 'Enviado ao cliente antes de fechar a escolha do menu do seu evento.',
                'subject' => 'Escolha o menu de {prompt:event} até {prompt:closes_on}',
                'body' => '<p>Olá, {prompt:name}!</p><p>A escolha do menu de <strong>{prompt:event}</strong> ({prompt:event_date}) fecha a {prompt:closes_on}. Escolha o menu e envie-o a {company} para aprovação antes dessa data.</p><p><a href="{prompt:action_url}">Escolher o menu no portal</a></p>',
            ],
            'es' => [
                'name' => 'Cierre de la elección del menú', 'description' => 'Se envía al cliente antes de que se cierre la elección del menú de su evento.',
                'subject' => 'Elija el menú de {prompt:event} antes del {prompt:closes_on}',
                'body' => '<p>¡Hola, {prompt:name}!</p><p>La elección del menú de <strong>{prompt:event}</strong> ({prompt:event_date}) se cierra el {prompt:closes_on}. Elija el menú y envíelo a {company} para su aprobación antes de esa fecha.</p><p><a href="{prompt:action_url}">Elegir el menú en el portal</a></p>',
            ],
            'fr' => [
                'name' => 'Clôture du choix du menu', 'description' => 'Envoyé au client avant la clôture du choix du menu de son événement.',
                'subject' => 'Choisissez le menu de {prompt:event} avant le {prompt:closes_on}',
                'body' => '<p>Bonjour {prompt:name},</p><p>Le choix du menu de <strong>{prompt:event}</strong> ({prompt:event_date}) se clôt le {prompt:closes_on}. Choisissez le menu et envoyez-le à {company} pour approbation avant cette date.</p><p><a href="{prompt:action_url}">Choisir le menu dans le portail</a></p>',
            ],
        ],
        'reminder_charge_due' => [
            'en' => [
                'name' => 'Payment due', 'description' => 'Sent to the client a few days before a charge on their event is due.',
                'subject' => 'Payment due on {prompt:due_on}: {prompt:description}',
                'body' => '<p>Hello, {prompt:name}!</p><p>A payment for <strong>{prompt:event}</strong> ({prompt:event_date}) is due on {prompt:due_on}: {prompt:description}, {prompt:amount}.</p><p><a href="{prompt:action_url}">See your payments in the portal</a></p><p>If you have already paid, thank you, and please ignore this message.</p>',
            ],
            'pt' => [
                'name' => 'Pagamento a vencer', 'description' => 'Enviado ao cliente alguns dias antes do vencimento de um pagamento do seu evento.',
                'subject' => 'Pagamento a vencer a {prompt:due_on}: {prompt:description}',
                'body' => '<p>Olá, {prompt:name}!</p><p>Um pagamento de <strong>{prompt:event}</strong> ({prompt:event_date}) vence a {prompt:due_on}: {prompt:description}, {prompt:amount}.</p><p><a href="{prompt:action_url}">Ver os seus pagamentos no portal</a></p><p>Se já pagou, obrigado, e ignore esta mensagem.</p>',
            ],
            'es' => [
                'name' => 'Pago próximo', 'description' => 'Se envía al cliente unos días antes del vencimiento de un pago de su evento.',
                'subject' => 'Pago con vencimiento el {prompt:due_on}: {prompt:description}',
                'body' => '<p>¡Hola, {prompt:name}!</p><p>Un pago de <strong>{prompt:event}</strong> ({prompt:event_date}) vence el {prompt:due_on}: {prompt:description}, {prompt:amount}.</p><p><a href="{prompt:action_url}">Ver sus pagos en el portal</a></p><p>Si ya ha pagado, gracias, y no tenga en cuenta este mensaje.</p>',
            ],
            'fr' => [
                'name' => 'Paiement à échéance', 'description' => 'Envoyé au client quelques jours avant l’échéance d’un paiement de son événement.',
                'subject' => 'Paiement dû le {prompt:due_on} : {prompt:description}',
                'body' => '<p>Bonjour {prompt:name},</p><p>Un paiement pour <strong>{prompt:event}</strong> ({prompt:event_date}) est dû le {prompt:due_on} : {prompt:description}, {prompt:amount}.</p><p><a href="{prompt:action_url}">Voir vos paiements dans le portail</a></p><p>Si vous avez déjà payé, merci, et ne tenez pas compte de ce message.</p>',
            ],
        ],
        'reminder_charge_overdue' => [
            'en' => [
                'name' => 'Payment overdue', 'description' => 'Sent to the client the day after a charge on their event fell due unpaid.',
                'subject' => 'Payment overdue: {prompt:description}',
                'body' => '<p>Hello, {prompt:name}!</p><p>A payment for <strong>{prompt:event}</strong> ({prompt:event_date}) was due on {prompt:due_on} and is still open: {prompt:description}, {prompt:amount}.</p><p><a href="{prompt:action_url}">See your payments in the portal</a></p><p>If you have already paid, thank you, and please ignore this message.</p>',
            ],
            'pt' => [
                'name' => 'Pagamento em atraso', 'description' => 'Enviado ao cliente no dia seguinte ao vencimento de um pagamento do seu evento que ficou por pagar.',
                'subject' => 'Pagamento em atraso: {prompt:description}',
                'body' => '<p>Olá, {prompt:name}!</p><p>Um pagamento de <strong>{prompt:event}</strong> ({prompt:event_date}) venceu a {prompt:due_on} e continua em aberto: {prompt:description}, {prompt:amount}.</p><p><a href="{prompt:action_url}">Ver os seus pagamentos no portal</a></p><p>Se já pagou, obrigado, e ignore esta mensagem.</p>',
            ],
            'es' => [
                'name' => 'Pago vencido', 'description' => 'Se envía al cliente el día después de que venza sin pagar un pago de su evento.',
                'subject' => 'Pago vencido: {prompt:description}',
                'body' => '<p>¡Hola, {prompt:name}!</p><p>Un pago de <strong>{prompt:event}</strong> ({prompt:event_date}) vencía el {prompt:due_on} y sigue pendiente: {prompt:description}, {prompt:amount}.</p><p><a href="{prompt:action_url}">Ver sus pagos en el portal</a></p><p>Si ya ha pagado, gracias, y no tenga en cuenta este mensaje.</p>',
            ],
            'fr' => [
                'name' => 'Paiement en retard', 'description' => 'Envoyé au client le lendemain de l’échéance d’un paiement de son événement resté impayé.',
                'subject' => 'Paiement en retard : {prompt:description}',
                'body' => '<p>Bonjour {prompt:name},</p><p>Un paiement pour <strong>{prompt:event}</strong> ({prompt:event_date}) était dû le {prompt:due_on} et reste à régler : {prompt:description}, {prompt:amount}.</p><p><a href="{prompt:action_url}">Voir vos paiements dans le portail</a></p><p>Si vous avez déjà payé, merci, et ne tenez pas compte de ce message.</p>',
            ],
        ],
    ];
}
