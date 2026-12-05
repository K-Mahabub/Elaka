<?php
/** Group chat actions (form posts): create, add, remove, leave, rename. */
require __DIR__ . '/includes/bootstrap.php';
$me = require_login();

if (!is_post()) {
    redirect('messages.php');
}
verify_csrf();

$groupId = (int)input('group_id');
$ids = array_map('intval', (array)($_POST['members'] ?? []));
$back = 'messages.php?group=' . $groupId;

switch (input('action')) {
    case 'create':
        [$ok, $result] = create_group($me, input('name'), $ids);
        if ($ok) {
            redirect('messages.php?group=' . $result);
        }
        flash('error', $result);
        redirect('messages.php?new_group=1');

    case 'add':
        [$ok, $result] = add_group_members($me, $groupId, $ids);
        break;

    case 'remove':
        [$ok, $result] = remove_group_member($me, $groupId, (int)input('user_id'));
        break;

    case 'leave':
        [$ok, $result] = leave_group($me, $groupId);
        $back = 'messages.php';
        break;

    case 'rename':
        [$ok, $result] = rename_group($me, $groupId, input('name'));
        break;

    default:
        [$ok, $result] = [false, 'Unknown action.'];
}
flash($ok ? 'success' : 'error', $result);
redirect($back);
