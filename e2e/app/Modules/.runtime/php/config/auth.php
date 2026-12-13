<?php

use App\Models\PassportUser;
use App\Models\User;

return [
    'guards' => [
        'web' => ['driver' => 'harmony', 'provider' => 'users'],
        'api' => ['driver' => 'passport', 'provider' => 'passport-users'],
    ],
    'providers' => [
        'users' => ['driver' => 'eloquent', 'model' => User::class],
        'passport-users' => ['driver' => 'eloquent', 'model' => PassportUser::class],
    ],
];
