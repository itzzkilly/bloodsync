<?php

function bloodsync_address_data(): array
{
    static $cache = null;
    if ($cache !== null) return $cache;

    $base = dirname(__DIR__) . '/address';
    $files = [
        'regions' => 'refregion.json',
        'provinces' => 'refprovince.json',
        'citymun' => 'refcitymun.json',
        'barangays' => 'refbrgy.json',
    ];
    $cache = [];
    foreach ($files as $key => $file) {
        $json = @file_get_contents($base . '/' . $file);
        $decoded = $json !== false ? json_decode($json, true) : null;
        $cache[$key] = is_array($decoded) && isset($decoded['RECORDS']) && is_array($decoded['RECORDS'])
            ? $decoded['RECORDS']
            : [];
    }

    return $cache;
}

function bloodsync_validate_chapter_location(string $locationType, array $codes): array
{
    $data = bloodsync_address_data();
    $regionCode = trim((string)($codes['region_code'] ?? ''));
    $provinceCode = trim((string)($codes['province_code'] ?? ''));
    $citymunCode = trim((string)($codes['citymun_code'] ?? ''));

    $regionName = null;
    foreach ($data['regions'] as $row) {
        if (($row['regCode'] ?? '') === $regionCode) { $regionName = (string)$row['regDesc']; break; }
    }
    $provinceName = null;
    foreach ($data['provinces'] as $row) {
        if (($row['provCode'] ?? '') === $provinceCode && ($row['regCode'] ?? '') === $regionCode) { $provinceName = (string)$row['provDesc']; break; }
    }
    if ($regionName === null || $provinceName === null) {
        return ['valid' => false, 'error' => 'Select a valid region and province.'];
    }
    if ($locationType === 'Province') {
        return ['valid' => true, 'province_name' => $provinceName, 'location_name' => $provinceName];
    }
    if ($locationType === 'City') {
        foreach ($data['citymun'] as $row) {
            if (($row['citymunCode'] ?? '') === $citymunCode && ($row['provCode'] ?? '') === $provinceCode) {
                return ['valid' => true, 'province_name' => $provinceName, 'location_name' => (string)$row['citymunDesc']];
            }
        }
        return ['valid' => false, 'error' => 'Select a city or municipality belonging to the selected province.'];
    }
    return ['valid' => false, 'error' => 'Choose Province or City.'];
}

function bloodsync_validate_address(array $codes): array
{
    $data = bloodsync_address_data();
    $regionCode = trim((string)($codes['region_code'] ?? ''));
    $provinceCode = trim((string)($codes['province_code'] ?? ''));
    $citymunCode = trim((string)($codes['citymun_code'] ?? ''));
    $barangayCode = trim((string)($codes['barangay_code'] ?? ''));

    $region = null;
    foreach ($data['regions'] as $row) {
        if (($row['regCode'] ?? '') === $regionCode) { $region = $row; break; }
    }
    $province = null;
    foreach ($data['provinces'] as $row) {
        if (($row['provCode'] ?? '') === $provinceCode && ($row['regCode'] ?? '') === $regionCode) { $province = $row; break; }
    }
    $citymun = null;
    foreach ($data['citymun'] as $row) {
        if (($row['citymunCode'] ?? '') === $citymunCode && ($row['provCode'] ?? '') === $provinceCode) { $citymun = $row; break; }
    }
    $barangay = null;
    foreach ($data['barangays'] as $row) {
        if (($row['brgyCode'] ?? '') === $barangayCode
            && ($row['provCode'] ?? '') === $provinceCode
            && ($row['citymunCode'] ?? '') === $citymunCode) { $barangay = $row; break; }
    }

    if (!$region || !$province || !$citymun || !$barangay) {
        return ['valid' => false, 'error' => 'The selected address does not match the Philippine address hierarchy.'];
    }
    return [
        'valid' => true,
        'region_name' => (string)$region['regDesc'],
        'province_name' => (string)$province['provDesc'],
        'citymun_name' => (string)$citymun['citymunDesc'],
        'barangay_name' => (string)$barangay['brgyDesc'],
        'readable' => trim(($barangay['brgyDesc'] ?? '') . ', ' . ($citymun['citymunDesc'] ?? '') . ', ' . ($province['provDesc'] ?? '') . ', ' . ($region['regDesc'] ?? ''), ', '),
    ];
}
