<?php

use App\Models\User;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('cafe:create-owner', function () {
    if (User::where('role', 'owner')->exists()) {
        $this->error('Owner account already exists.');

        return 1;
    }
    $email = env('AN_NAM_OWNER_EMAIL');
    $password = env('AN_NAM_OWNER_PASSWORD');
    if (! $email || ! $password || strlen($password) < 12) {
        $this->error('Set AN_NAM_OWNER_EMAIL and AN_NAM_OWNER_PASSWORD (12+ characters) in process environment.');

        return 1;
    }
    $user = User::create(['name' => 'Chủ quán', 'email' => $email, 'password' => $password]);
    $user->role = 'owner';
    $user->save();
    $this->info('Owner account created.');

    return 0;
})->purpose('Create the first owner account using process environment variables');

Schedule::command('cafe:backup --keep=30')
    ->dailyAt('02:30')
    ->timezone('Asia/Ho_Chi_Minh')
    ->withoutOverlapping()
    ->description('Sao lưu cơ sở dữ liệu hằng ngày, giữ 30 bản gần nhất');
