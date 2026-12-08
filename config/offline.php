<?php

return [
    // Zero keeps a verified device available until logout or an online authorization denial.
    'access_hours' => (int) env('OFFLINE_ACCESS_HOURS', 0),
];
