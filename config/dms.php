<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Meta review confidence threshold
    |--------------------------------------------------------------------------
    |
    | Uploads scored below this value are flagged needs_review so users can
    | confirm or correct reference / subject / folder in the search UI.
    |
    */
    'meta_review_min_confidence' => (float) env('DOC_META_REVIEW_MIN_CONFIDENCE', 0.75),
];
