<?php
/** Service Directory actions: admin approve / reject, and submitter delete. POST only. */
require __DIR__ . '/includes/bootstrap.php';
$me = require_login();

if (!is_post()) {
    redirect('services.php');
}
verify_csrf();

$action = input('action');
$svc = get_service((int)input('id'));
$return = safe_return($_POST['return'] ?? null, 'services.php');

if (!$svc) {
    flash('error', 'That service listing no longer exists.');
    redirect($return);
}

switch ($action) {
    case 'approve':
    case 'reject':
        if (!service_can_review($me)) {
            flash('error', 'Only admins can approve or reject service listings.');
            break;
        }
        service_review($svc, $action === 'approve' ? 'approved' : 'rejected', (int)$me['id'], input('note'));
        flash('success', '“' . $svc['name'] . '” ' . ($action === 'approve' ? 'approved and published.' : 'rejected.'));
        break;

    case 'delete':
        if ((int)$svc['user_id'] !== (int)$me['id'] && !service_can_review($me)) {
            flash('error', 'You can only delete your own service listings.');
            break;
        }
        q('DELETE FROM service_providers WHERE id = ?', [$svc['id']]);
        flash('success', 'Service listing deleted.');
        $return = (int)$svc['user_id'] === (int)$me['id'] ? 'services.php?mine=1' : 'moderation.php?tab=services';
        break;

    default:
        flash('error', 'Unknown action.');
}
redirect($return);
