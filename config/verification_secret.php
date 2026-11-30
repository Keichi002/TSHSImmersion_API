<?php
// =========================================================================
// DepEd Work Immersion Portal — Supervisor Verification Encryption Secret
// =========================================================================
// AES-256 Server-Side Encryption Key for TIN and Government ID Numbers
// Under the Philippine Data Privacy Act of 2012 (RA 10173).
// DO NOT expose or log this key.
// =========================================================================

if (!defined('SUPERVISOR_DATA_ENCRYPTION_KEY')) {
    define('SUPERVISOR_DATA_ENCRYPTION_KEY', 'a6b4a7e6159eee7631eadf528904c061a0df7bd09e61724583f4e4f4987b04a0');
}
