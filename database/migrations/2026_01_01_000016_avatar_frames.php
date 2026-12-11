<?php

// Avatar frames: the player's chosen frame. NULL = automatic (best frame the
// current rank unlocks), 'none' = no frame, otherwise a catalog key from the
// `avatars.frames` setting. Whether it is still unlocked is checked on read.

return [
    'up' => [
        "ALTER TABLE users ADD COLUMN avatar_frame VARCHAR(64) NULL AFTER avatar",
    ],
    'down' => [
        'ALTER TABLE users DROP COLUMN avatar_frame',
    ],
];
