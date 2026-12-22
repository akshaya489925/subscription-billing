<?php

return [
    'requests_per_minute' => (int) env('USAGE_REQUESTS_PER_MINUTE', 120),
    'late_window_hours' => 72,
];
