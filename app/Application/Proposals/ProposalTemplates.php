<?php

namespace App\Application\Proposals;

/**
 * The starting texts of the three proposal system templates (root docs/32
 * §3, §4), one per language: `proposal_document` (the PDF), `proposal_sent`
 * and `proposal_accepted` (the e-mails to the person).
 *
 * SystemTemplateSeeder writes them into every tenant, where the business
 * edits them in Settings > Templates; the renderers fall back to them when
 * a tenant has none. One source, so the two never drift apart.
 *
 * The document's values are escaped by ProposalMergeContext and the e-mails'
 * by the sender; these bodies hold no value of their own.
 */
final class ProposalTemplates
{
    public const DOCUMENT = 'proposal_document';

    public const SENT = 'proposal_sent';

    public const ACCEPTED = 'proposal_accepted';

    /** Every system template a proposal brings, each seeded in the four LOCALES. */
    public const KEYS = [self::DOCUMENT, self::SENT, self::ACCEPTED];

    public const LOCALES = ['en', 'pt', 'es', 'fr'];

    /** @return array{name: string, description: string, subject: ?string, body: string} */
    public static function document(string $locale): array
    {
        $t = self::DOCUMENT_TEXT[$locale] ?? self::DOCUMENT_TEXT['en'];

        $body = <<<HTML
<table style="width:100%; border-collapse:collapse;"><tr>
<td style="font-size:14pt; font-weight:bold;">{company}</td>
<td style="text-align:right; color:#4b5563;">{$t['proposal']} {proposal.number} · {$t['version']} {proposal.version}</td>
</tr></table>
<h1 style="font-size:18pt; margin:6mm 0 1mm 0;">{proposal.title}</h1>
<p style="color:#4b5563; margin:0 0 4mm 0;">{$t['date']}: {proposal.date} · {$t['valid_until']}: {proposal.valid_until}</p>
<table style="width:100%; border-collapse:collapse;"><tr>
<td style="width:50%; vertical-align:top;"><h3 style="font-size:11pt; margin:0 0 1mm 0;">{$t['prepared_for']}</h3>{contact.name}<br>{contact.email}<br>{contact.phone}</td>
<td style="width:50%; vertical-align:top;"><h3 style="font-size:11pt; margin:0 0 1mm 0;">{$t['event']}</h3>{$t['space']}: {event.space}<br>{$t['event_date']}: {event.date}<br>{$t['guests']}: {event.guests}</td>
</tr></table>
<h2 style="font-size:12pt; margin:6mm 0 2mm 0;">{$t['included']}</h2>
{proposal.lines}
<table style="width:55%; margin-left:45%; border-collapse:collapse; margin-top:3mm;">
<tr><td style="padding:1mm;">{$t['subtotal']}</td><td style="text-align:right; padding:1mm;">{proposal.subtotal}</td></tr>
<tr><td style="padding:1mm;">{$t['discount']}</td><td style="text-align:right; padding:1mm;">−{proposal.discount}</td></tr>
<tr><td style="padding:1mm;">{$t['tax']} ({proposal.tax_rate})</td><td style="text-align:right; padding:1mm;">{proposal.tax}</td></tr>
<tr><td style="padding:1mm; font-weight:bold; border-top:0.3mm solid #374151;">{$t['total']}</td><td style="text-align:right; padding:1mm; font-weight:bold; border-top:0.3mm solid #374151;">{proposal.total}</td></tr>
</table>
<h2 style="font-size:12pt; margin:6mm 0 2mm 0;">{$t['schedule']}</h2>
{proposal.schedule}
<h2 style="font-size:12pt; margin:6mm 0 2mm 0;">{$t['terms']}</h2>
{proposal.terms}
<p style="margin-top:6mm; color:#4b5563;">{$t['signing']}</p>
HTML;

        return ['name' => $t['name'], 'description' => $t['description'], 'subject' => null, 'body' => $body];
    }

    /** @return array{name: string, description: string, subject: string, body: string} */
    public static function sentEmail(string $locale): array
    {
        return self::SENT_TEXT[$locale] ?? self::SENT_TEXT['en'];
    }

    /** @return array{name: string, description: string, subject: string, body: string} */
    public static function acceptedEmail(string $locale): array
    {
        return self::ACCEPTED_TEXT[$locale] ?? self::ACCEPTED_TEXT['en'];
    }

    private const DOCUMENT_TEXT = [
        'en' => [
            'name' => 'Proposal document', 'description' => 'The PDF of a proposal, which is also its contract.',
            'proposal' => 'Proposal', 'version' => 'version', 'date' => 'Date', 'valid_until' => 'Valid until',
            'prepared_for' => 'Prepared for', 'event' => 'The event', 'space' => 'Space', 'event_date' => 'Date', 'guests' => 'Estimated guests',
            'included' => 'What is included', 'subtotal' => 'Subtotal', 'discount' => 'Discount', 'tax' => 'Tax', 'total' => 'Total',
            'schedule' => 'Payment schedule', 'terms' => 'Terms',
            'signing' => 'Accepting this proposal in the portal is signing it, together with its terms.',
        ],
        'pt' => [
            'name' => 'Documento da proposta', 'description' => 'O PDF de uma proposta, que é também o seu contrato.',
            'proposal' => 'Proposta', 'version' => 'versão', 'date' => 'Data', 'valid_until' => 'Válida até',
            'prepared_for' => 'Preparada para', 'event' => 'O evento', 'space' => 'Espaço', 'event_date' => 'Data', 'guests' => 'Convidados previstos',
            'included' => 'O que está incluído', 'subtotal' => 'Subtotal', 'discount' => 'Desconto', 'tax' => 'Impostos', 'total' => 'Total',
            'schedule' => 'Plano de pagamentos', 'terms' => 'Condições',
            'signing' => 'Aceitar esta proposta no portal equivale a assiná-la, juntamente com as suas condições.',
        ],
        'es' => [
            'name' => 'Documento de la propuesta', 'description' => 'El PDF de una propuesta, que es también su contrato.',
            'proposal' => 'Propuesta', 'version' => 'versión', 'date' => 'Fecha', 'valid_until' => 'Válida hasta',
            'prepared_for' => 'Preparada para', 'event' => 'El evento', 'space' => 'Espacio', 'event_date' => 'Fecha', 'guests' => 'Invitados previstos',
            'included' => 'Qué incluye', 'subtotal' => 'Subtotal', 'discount' => 'Descuento', 'tax' => 'Impuestos', 'total' => 'Total',
            'schedule' => 'Calendario de pagos', 'terms' => 'Condiciones',
            'signing' => 'Aceptar esta propuesta en el portal equivale a firmarla, junto con sus condiciones.',
        ],
        'fr' => [
            'name' => 'Document de la proposition', 'description' => 'Le PDF d’une proposition, qui en est aussi le contrat.',
            'proposal' => 'Proposition', 'version' => 'version', 'date' => 'Date', 'valid_until' => 'Valable jusqu’au',
            'prepared_for' => 'Préparée pour', 'event' => 'L’événement', 'space' => 'Espace', 'event_date' => 'Date', 'guests' => 'Invités prévus',
            'included' => 'Ce qui est inclus', 'subtotal' => 'Sous-total', 'discount' => 'Remise', 'tax' => 'Taxes', 'total' => 'Total',
            'schedule' => 'Échéancier', 'terms' => 'Conditions',
            'signing' => 'Accepter cette proposition dans le portail vaut signature, conditions comprises.',
        ],
    ];

    private const SENT_TEXT = [
        'en' => [
            'name' => 'Proposal sent', 'description' => 'Sent to the person when a proposal is sent to them.',
            'subject' => '{company} sent you a proposal: {prompt:proposal_title}',
            'body' => '<p>Hello, {prompt:name}!</p><p>{company} sent you a proposal: <strong>{prompt:proposal_title}</strong> ({prompt:proposal_number}), for {prompt:total}. It is valid until {prompt:valid_until}.</p><p><a href="{prompt:action_url}">Read it and accept it in the portal</a></p>',
        ],
        'pt' => [
            'name' => 'Proposta enviada', 'description' => 'Enviado à pessoa quando lhe é enviada uma proposta.',
            'subject' => '{company} enviou-lhe uma proposta: {prompt:proposal_title}',
            'body' => '<p>Olá, {prompt:name}!</p><p>{company} enviou-lhe uma proposta: <strong>{prompt:proposal_title}</strong> ({prompt:proposal_number}), no valor de {prompt:total}. É válida até {prompt:valid_until}.</p><p><a href="{prompt:action_url}">Leia-a e aceite-a no portal</a></p>',
        ],
        'es' => [
            'name' => 'Propuesta enviada', 'description' => 'Se envía a la persona cuando se le envía una propuesta.',
            'subject' => '{company} le ha enviado una propuesta: {prompt:proposal_title}',
            'body' => '<p>¡Hola, {prompt:name}!</p><p>{company} le ha enviado una propuesta: <strong>{prompt:proposal_title}</strong> ({prompt:proposal_number}), por {prompt:total}. Es válida hasta el {prompt:valid_until}.</p><p><a href="{prompt:action_url}">Léala y acéptela en el portal</a></p>',
        ],
        'fr' => [
            'name' => 'Proposition envoyée', 'description' => 'Envoyé à la personne quand une proposition lui est envoyée.',
            'subject' => '{company} vous a envoyé une proposition : {prompt:proposal_title}',
            'body' => '<p>Bonjour {prompt:name},</p><p>{company} vous a envoyé une proposition : <strong>{prompt:proposal_title}</strong> ({prompt:proposal_number}), pour {prompt:total}. Elle est valable jusqu’au {prompt:valid_until}.</p><p><a href="{prompt:action_url}">La lire et l’accepter dans le portail</a></p>',
        ],
    ];

    private const ACCEPTED_TEXT = [
        'en' => [
            'name' => 'Proposal accepted', 'description' => 'Sent to the person when their acceptance of a proposal is recorded.',
            'subject' => 'Your proposal from {company} is accepted: {prompt:proposal_title}',
            'body' => '<p>Hello, {prompt:name}!</p><p>Thank you: the proposal <strong>{prompt:proposal_title}</strong> ({prompt:proposal_number}) was accepted on {prompt:accepted_at}, for {prompt:total}. The signed copy is in the portal.</p><p><a href="{prompt:action_url}">Open it in the portal</a></p>',
        ],
        'pt' => [
            'name' => 'Proposta aceite', 'description' => 'Enviado à pessoa quando a aceitação de uma proposta fica registada.',
            'subject' => 'A sua proposta de {company} foi aceite: {prompt:proposal_title}',
            'body' => '<p>Olá, {prompt:name}!</p><p>Obrigado: a proposta <strong>{prompt:proposal_title}</strong> ({prompt:proposal_number}) foi aceite a {prompt:accepted_at}, no valor de {prompt:total}. A cópia assinada está no portal.</p><p><a href="{prompt:action_url}">Abrir no portal</a></p>',
        ],
        'es' => [
            'name' => 'Propuesta aceptada', 'description' => 'Se envía a la persona cuando queda registrada su aceptación de una propuesta.',
            'subject' => 'Su propuesta de {company} ha sido aceptada: {prompt:proposal_title}',
            'body' => '<p>¡Hola, {prompt:name}!</p><p>Gracias: la propuesta <strong>{prompt:proposal_title}</strong> ({prompt:proposal_number}) se aceptó el {prompt:accepted_at}, por {prompt:total}. La copia firmada está en el portal.</p><p><a href="{prompt:action_url}">Abrirla en el portal</a></p>',
        ],
        'fr' => [
            'name' => 'Proposition acceptée', 'description' => 'Envoyé à la personne quand son acceptation d’une proposition est enregistrée.',
            'subject' => 'Votre proposition de {company} est acceptée : {prompt:proposal_title}',
            'body' => '<p>Bonjour {prompt:name},</p><p>Merci : la proposition <strong>{prompt:proposal_title}</strong> ({prompt:proposal_number}) a été acceptée le {prompt:accepted_at}, pour {prompt:total}. La copie signée est dans le portail.</p><p><a href="{prompt:action_url}">L’ouvrir dans le portail</a></p>',
        ],
    ];
}
