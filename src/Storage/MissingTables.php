<?php

namespace Doppar\Cynosure\Storage;

use PDOException;
use RuntimeException;

class MissingTables extends RuntimeException
{
    /**
     * @param PDOException $previous
     */
    public function __construct(PDOException $previous)
    {
        parent::__construct(
            'The Cynosure tables do not exist. Run: php pool vendor:publish --launcher="Doppar\Cynosure\CynosureLauncher", then: php pool migrate',
            0,
            $previous
        );
    }
}
