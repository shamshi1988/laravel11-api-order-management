<?php

return [
    // Pending (unpaid) orders older than this are cancelled and their stock released.
    'pending_timeout_minutes' => (int) env('ORDER_PENDING_TIMEOUT_MINUTES', 30),
];
