<?php

use Illuminate\Support\Facades\Route;
use Laravel\Ai\Enums\Lab;

use function Laravel\Ai\agent;

Route::get('/ask', fn () => agent('Answer briefly.')->prompt('hi', provider: Lab::Gemini, model: 'gemini-2.5-pro'));
