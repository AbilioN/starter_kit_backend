<?php

declare(strict_types=1);

// Records the product depends on: refused whoever asks (ProtectedRecordException).
return [
    'super_admin_role_delete' => 'El rol super-admin no se puede eliminar.',
    'super_admin_role_rename' => 'El rol super-admin no se puede renombrar: el sistema lo encuentra por su nombre. Su descripción se puede cambiar.',
    'system_template_delete' => 'Las plantillas de correo del sistema no se pueden eliminar. Desactívela: sus correos usarán otro idioma o el texto predeterminado, y se puede volver a activar.',
];
