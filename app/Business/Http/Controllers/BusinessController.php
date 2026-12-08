<?php

namespace App\Business\Http\Controllers;

use App\Business\Models\Setting;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\CurrentShop;
use Illuminate\Http\Exceptions\HttpResponseException;

/** What every Business tools page controller shares: the shop, and its settings once set up. */
abstract class BusinessController extends Controller
{
    protected function shop(): User
    {
        return CurrentShop::get();
    }

    /** The shop's settings; a shop that has not done the set-up page is sent there first. */
    protected function settings(): Setting
    {
        return Setting::current() ?? throw new HttpResponseException(redirect()->route('seller.business.setup'));
    }
}
