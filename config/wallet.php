<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Wallet Transaction Limits
    |--------------------------------------------------------------------------
    */
    'daily_limit'               => env('WALLET_DAILY_LIMIT', 50000),
    'single_transfer_limit'     => env('WALLET_SINGLE_TRANSFER_LIMIT', 200000),
    'min_transfer_amount'       => 10,
    'min_funding_amount'        => 100,
    'max_funding_amount'        => 5000000,
    'min_withdrawal_amount'     => 100,

    /*
    |--------------------------------------------------------------------------
    | Referral
    |--------------------------------------------------------------------------
    */
    'referral_reward_amount'    => env('REFERRAL_REWARD_AMOUNT', 500),

    /*
    |--------------------------------------------------------------------------
    | Transaction Fee (percentage)
    | Set to 0 for no fee
    |--------------------------------------------------------------------------
    */
    'transaction_fee_percentage' => env('TRANSACTION_FEE_PERCENTAGE', 0),

    /*
    |--------------------------------------------------------------------------
    | KYC Tier Limits
    |--------------------------------------------------------------------------
    */
    'kyc_tiers' => [
        1 => ['daily_limit' => 50000,  'single_limit' => 20000],
        2 => ['daily_limit' => 200000, 'single_limit' => 100000],
        3 => ['daily_limit' => 500000, 'single_limit' => 200000],
    ],

];