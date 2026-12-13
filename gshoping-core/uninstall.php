<?php
/**
 * Uninstall handler.
 *
 * Business records are deliberately preserved when this plugin is deleted.
 * A future owner-controlled data export/deletion workflow must be implemented
 * and tested before any destructive uninstall option is introduced.
 *
 * @package Gshoping
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// Intentionally do not delete Gshoping tables, options, roles or audit records.
