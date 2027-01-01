<?php

function _db($override = null, $reset = false)
{
    static $db = null;
    if ($reset)
    {
        $db = null;
        if (is_null($override))
        {
            return null;
        }
    }
    if (!is_null($override))
    {
        $db = $override;
        return $db;
    }
    if (is_null($db))
    {
        $db = new PDO(
            'mysql:host='.DB_HOST.';dbname='.DB_NAME,
            DB_USER,
            DB_PASSWORD,
            [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]
        );
    }
    return $db;
}
