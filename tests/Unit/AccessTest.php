<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class AccessTest extends TestCase
{
    protected function setUp(): void
    {
        feuer_test_reset();
    }

    public function test_guest_has_no_access(): void
    {
        $GLOBALS['feuer_test']['logged_in'] = false;
        $GLOBALS['feuer_test']['caps'] = ['manage_options'];
        $access = new Feuer_Kontaktform_Support_Access(new Feuer_Test_In_Memory_Store());

        self::assertFalse($access->can('tickets_view'));
    }

    public function test_admin_has_every_permission(): void
    {
        $GLOBALS['feuer_test']['caps'] = ['manage_options'];
        $access = new Feuer_Kontaktform_Support_Access(new Feuer_Test_In_Memory_Store());

        self::assertTrue($access->can('settings_manage'));
    }

    public function test_role_matrix_grants_only_configured_permissions(): void
    {
        $store = new Feuer_Test_In_Memory_Store();
        $store->settings['role_access'] = ['editor' => ['tickets_view' => 1]];
        $access = new Feuer_Kontaktform_Support_Access($store);

        self::assertTrue($access->can('tickets_view'));
        self::assertFalse($access->can('tickets_reply'));
    }
}
