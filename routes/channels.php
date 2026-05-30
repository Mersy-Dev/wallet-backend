<?php

use Illuminate\Support\Facades\Broadcast;

/*
|--------------------------------------------------------------------------
| Broadcast Channels
|--------------------------------------------------------------------------
| Each private channel must be authorized here.
| Laravel verifies the logged-in user matches the channel ID
| before allowing them to subscribe.
*/

// Wallet channel — real-time balance updates
// Frontend subscribes to: private-wallet.{userId}
Broadcast::channel('wallet.{userId}', function ($user, $userId) {
    return (int) $user->id === (int) $userId;
});

// Notifications channel — budget alerts, system messages
// Frontend subscribes to: private-notifications.{userId}
Broadcast::channel('notifications.{userId}', function ($user, $userId) {
    return (int) $user->id === (int) $userId;
});