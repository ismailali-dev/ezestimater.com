<?php

/*
|--------------------------------------------------------------------------
| "New Users Viewer" admin role
|--------------------------------------------------------------------------
|
| A restricted admin-panel login that can only open the Contractors list
| (newest sign-ups first, with the signup date). Everything else in the panel
| (dashboard, revenue, subscriptions, settings, ...) is blocked for it by
| App\Http\Middleware\RestrictNewUsersViewer.
|
| Create the account with:
|     php artisan admin:create-new-users-viewer someone@example.com
|
*/

$days = env('NEW_USERS_VIEWER_DAYS');

return [

    // Leave NEW_USERS_VIEWER_DAYS unset to show every contractor (newest first). Set it to a number, e.g. 7,
    // to show only contractors who signed up within that many days (today counts as day 0).
    'days' => ($days === null || $days === '') ? null : max(0, (int) $days),

];
