<?php

declare(strict_types=1);

// Records the product depends on: refused whoever asks (ProtectedRecordException).
return [
    'super_admin_role_delete' => 'The super-admin role cannot be deleted.',
    'super_admin_role_rename' => 'The super-admin role cannot be renamed: the product finds it by its name. Its description can be changed.',
    'system_template_delete' => 'System e-mail templates cannot be deleted. Deactivate it instead: its e-mails then use another language or the default text, and it can be turned back on.',
];
