<?php
/**
 * Live updates endpoint polled by assets/js/app.js (GET, JSON).
 *
 *   ?after=<audit id>&after_op=<operation id>
 *   -> {signed_in, expires_in, cursor, op_cursor, changes: [{action, entity_type, entity_id, module, user_id, self}]}
 *
 * Polls sent with "X-Live-Poll: passive" do not extend the idle timeout (see session_boot()).
 */
defined('APP_ROOT') || exit;

page(['layout' => false]);
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    json_response(['error' => 'Method not allowed'], 405);
}
$expiresIn = session_expires_in();
// Release the session lock straight away so polling never blocks other requests.
session_write_close();
header('Cache-Control: no-store');

$after = max(0, (int) query('after', 0));
$afterOp = max(0, (int) query('after_op', 0));
json_response(['signed_in' => true, 'expires_in' => $expiresIn] + live_changes($after, $afterOp));
