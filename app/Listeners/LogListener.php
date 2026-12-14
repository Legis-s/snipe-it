<?php

namespace App\Listeners;

use App\Events\CheckoutableRent;
use App\Events\CheckoutableSell;

class LogListener
{
    public function handleCheckoutableSell(CheckoutableSell $event): void
    {
        $event->checkoutable->logSell(
            $event->note,
            $event->checkedOutTo,
            $event->checkoutable->last_checkout,
            $event->originalValues
        );
    }

    public function handleCheckoutableRent(CheckoutableRent $event): void
    {
        $event->checkoutable->logRent(
            $event->note,
            $event->checkedOutTo,
            $event->checkoutable->last_checkout,
            $event->originalValues
        );
    }
}
