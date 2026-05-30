<?php

use Illuminate\Support\Facades\Broadcast;

// Authorize user to listen on their own private wallet channel
// Channel name: private-wallet.{userId}
Broadcast::channel('wallet.{userId}', function ($user, $userId) {
    return (int) $user->id === (int) $userId;
});