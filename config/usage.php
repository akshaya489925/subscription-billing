<?php

return [
    'requests_per_minute' => (int) env('USAGE_REQUESTS_PER_MINUTE', 120),
    'late_window_hours' => 72,
    'aggregation_chunk_size' => (int) env('USAGE_AGGREGATION_CHUNK_SIZE', 5000),
];
