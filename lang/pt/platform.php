<?php

declare(strict_types=1);

// A plataforma de clientes e o portal (docs/29 na raiz).
return [
    'errors' => [
        'missing_token' => 'Este pedido não traz nenhum token.',
        'invalid_token' => 'O token não é válido.',
        'token_expired' => 'O token expirou.',
        'wrong_tenant' => 'O token foi emitido para outra empresa.',
        'replayed' => 'Este token já foi usado.',
        'body_mismatch' => 'O corpo do pedido não corresponde à assinatura.',
        'subject_required' => 'Este pedido tem de ser feito em nome de uma pessoa.',
        'jwks_unavailable' => 'Não é possível obter as chaves da plataforma neste momento. Tente de novo daqui a pouco.',
        'not_a_client' => 'Não tem acesso ao portal desta empresa.',
        'idempotency_key_required' => 'É obrigatório o cabeçalho Idempotency-Key.',
        'contact_linked' => 'Este contacto já está associado a outra conta.',
        'account_linked' => 'Esta conta já está associada a outro contacto.',
        'invitation_not_found' => 'Este convite não foi enviado a este contacto.',
        'no_pipeline' => 'Esta empresa não tem nenhum pipeline ativo para receber a mensagem.',
        'not_listed' => 'Esta empresa não está listada.',
        'not_adaptable' => 'O mobiliário deste espaço não pode ser reorganizado a partir do portal.',
        'module_off' => 'Esta função não está disponível para este evento.',
        'not_found' => 'Não encontrado.',
        'method_not_allowed' => 'Este método não é permitido aqui.',
        'too_many_requests' => 'Demasiados pedidos. Tente de novo daqui a um minuto.',
        'http_error' => 'Não foi possível tratar o pedido.',
    ],

    'inquiry_deal_title' => 'Pedido de :name',

    'notifications' => [
        'inquiry_title' => 'Novo pedido de :name',
        'inquiry_message' => ':name escreveu através da plataforma: “:excerpt”',
    ],

    'invite' => [
        'no_email' => 'Adicione um endereço de e-mail antes de convidar este contacto.',
        'already_linked' => 'Este contacto já tem uma conta na plataforma.',
    ],

    'end' => [
        'not_a_client' => 'Este contacto não tem acesso ao portal.',
    ],

    'portal' => [
        'sections' => [
            'events' => 'Os seus eventos',
        ],
    ],
];
