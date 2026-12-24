<?php

namespace App\Http\Controllers;

use App\Http\Resources\SelfNotificationResource;

class SelfNotificationController extends MobileNotificationController
{
    protected const RESOURCE_CLASS = SelfNotificationResource::class;
}
