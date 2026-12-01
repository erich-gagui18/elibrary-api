<?php

/*
 * Wasmer's PHP build does not include mb_split() (mbstring regex support), but Laravel calls it,
 * for example when it turns a driver name into a class name. This stand-in uses preg_split with
 * the unicode flag and behaves the same for the patterns Laravel uses (such as \s+).
 */
if (! function_exists('mb_split')) {
    function mb_split(string $pattern, string $string, int $limit = -1): array|false
    {
        return preg_split('~'.str_replace('~', '\~', $pattern).'~u', $string, $limit);
    }
}