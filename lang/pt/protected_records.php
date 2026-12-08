<?php

declare(strict_types=1);

// Records the product depends on: refused whoever asks (ProtectedRecordException).
return [
    'super_admin_role_delete' => 'O papel super-admin não pode ser excluído.',
    'super_admin_role_rename' => 'O papel super-admin não pode ser renomeado: o sistema o encontra pelo nome. A descrição pode ser alterada.',
    'system_template_delete' => 'Templates de e-mail do sistema não podem ser excluídos. Desative-o: os e-mails passam a usar outro idioma ou o texto padrão, e ele pode ser reativado.',
];
