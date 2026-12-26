<?php

namespace App\Models;

/** A period the system announced a report for. */
class ReportRun extends BaseModel
{
    protected $casts = ['from_on' => 'date:Y-m-d', 'to_on' => 'date:Y-m-d'];
}
