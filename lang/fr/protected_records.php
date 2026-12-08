<?php

declare(strict_types=1);

// Records the product depends on: refused whoever asks (ProtectedRecordException).
return [
    'super_admin_role_delete' => 'Le rôle super-admin ne peut pas être supprimé.',
    'super_admin_role_rename' => 'Le rôle super-admin ne peut pas être renommé : le système le retrouve par son nom. Sa description peut être modifiée.',
    'system_template_delete' => 'Les modèles d’e-mail système ne peuvent pas être supprimés. Désactivez-le : ses e-mails utiliseront une autre langue ou le texte par défaut, et il pourra être réactivé.',
];
