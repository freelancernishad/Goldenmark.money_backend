<?php
use Illuminate\Support\Facades\Route;
use App\Http\Middleware\AuthenticateAdmin;
use App\Http\Controllers\Common\Twilio\TwilioController;

Route::post('twilio/send-sms', [TwilioController::class, 'send'])->middleware(AuthenticateAdmin::class);
