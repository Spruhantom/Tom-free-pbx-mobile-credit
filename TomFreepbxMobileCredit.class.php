<?php
/**
 * Tom FreePBX Mobile Credit - FreePBX BMO entry point.
 * Copyright (C) TomOS / Toms Tech Support
 * Licensed under GPL-3.0-or-later.
 */
namespace FreePBX\modules;

if (!defined('FREEPBX_IS_AUTH')) {
    die('No direct script access allowed');
}

class TomFreepbxMobileCredit implements \BMO
{
    public function __construct($freepbx = null)
    {
    }

    public function install(): void
    {
        // Database tables are provisioned by install.php.
    }

    public function uninstall(): void
    {
        // Deliberately retain billing history. Uninstall must never erase financial records.
    }

    public function backup(): array
    {
        return ['schema_version' => 1];
    }

    public function restore($backup): void
    {
        // Data restoration is handled by the FreePBX backup framework/database backup.
    }

    public function doConfigPageInit($page): void
    {
        // Administrative mutations will be added with CSRF and permission checks.
    }
}
