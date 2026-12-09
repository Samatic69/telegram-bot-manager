<?php
declare(strict_types=1);

function releaseTimeTehran(string $timestamp): string
{
    $utc = new DateTimeZone('UTC');
    $date = DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i:s\\Z', $timestamp, $utc);
    if (!$date || $date->format('Y-m-d\\TH:i:s\\Z') !== $timestamp) return 'نامشخص';
    return $date->setTimezone(new DateTimeZone('Asia/Tehran'))->format('Y-m-d H:i');
}
