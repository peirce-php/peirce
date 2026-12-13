<?php

declare(strict_types=1);

/*
 * Manifest of the blog module (D38): what it needs and how its tests run. Read by `peirce new` and `peirce test`,
 * never by requests.
 */

return [
    'requires' => ['auth', 'dashboard'],
    // The widest comment mode, so every path of the blog can be tested; the others are tested with test_php().
    'test_env' => ['BLOG_COMMENTS' => 'everyone'],
];
