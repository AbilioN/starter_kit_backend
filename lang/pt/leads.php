<?php

// Formulários de pedidos no site do próprio tenant (root docs/35).
return [
    'defaults' => [
        'title' => 'Peça-nos informações',
        'intro' => '',
        'submit_label' => 'Enviar',
        'success_message' => 'Obrigado. Recebemos o seu pedido e entraremos em contacto em breve.',
        'consent_label' => 'Aceito que os meus dados sejam usados para responder a este pedido.',
    ],

    'fields' => [
        'name' => 'Nome',
        'email' => 'E-mail',
        'phone' => 'Telefone',
        'organization' => 'Empresa ou organização',
        'message' => 'Mensagem',
        'consent' => 'consentimento',
    ],

    'page' => [
        'required' => 'obrigatório',
        'choose' => 'Escolha…',
        'privacy' => 'Política de privacidade',
        'errors' => 'Verifique os campos assinalados abaixo.',
        'contact_needed' => 'Indique um e-mail ou um telefone para lhe podermos responder.',
        'too_many' => 'Demasiados pedidos a partir desta ligação. Tente novamente mais tarde.',
        'unavailable_title' => 'Este formulário não está disponível',
        'unavailable_body' => 'Pode ter sido desativado ou substituído. Contacte diretamente a empresa.',
        'sent_title' => 'Pedido enviado',
        'frame_title' => 'Formulário de contacto',
    ],

    'deal_title' => 'Pedido de :name',
    'activity_no_message' => 'Enviou o formulário “:form”.',

    'notifications' => [
        'title' => 'Novo pedido de “:form”: :name',
        'message' => ':name escreveu: “:excerpt”',
        'message_empty' => ':name enviou o formulário.',
        'duplicate_email' => 'Possível duplicado: mesmo e-mail que :other.',
        'duplicate_phone' => 'Possível duplicado: mesmo telefone que :other.',
    ],

    'email' => [
        'open' => 'Abrir no painel',
        'footer' => 'Recebe esta mensagem por responder aos pedidos deste formulário em :company. Pode alterá-lo em Configurações, em Formulários de pedidos.',
    ],

    'errors' => [
        'unknown_field' => 'Este campo não pode ser usado num formulário.',
        'duplicate_field' => 'Este campo está duas vezes no formulário.',
        'contact_field_needed' => 'Um formulário precisa de um campo de e-mail ou de telefone, senão ninguém pode responder.',
        'pipeline_inactive' => 'Este pipeline está desativado.',
        'admin_inactive' => 'Esta pessoa não está ativa.',
        'no_pipeline' => 'Não há nenhum pipeline ativo para receber pedidos.',
    ],
];
