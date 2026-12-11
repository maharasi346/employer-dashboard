<?php

function profilePhotoSrc(?string $path): ?string
{
    $path = trim((string) $path);

    if ($path === '') {
        return null;
    }

    $normalized = str_replace('\\', '/', $path);

    if (!str_starts_with($normalized, 'uploads/profile_photos/')) {
        return null;
    }

    $fullPath = __DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $normalized);

    return is_file($fullPath) ? $normalized : null;
}

function profilePhotoMarkup(?string $path, string $fallbackText, string $className, string $altText): string
{
    $src = profilePhotoSrc($path);
    $fallbackText = trim($fallbackText) !== '' ? $fallbackText : 'U';
    $class = htmlspecialchars($className, ENT_QUOTES, 'UTF-8');

    if ($src !== null) {
        return sprintf(
            '<span class="%s"><img src="%s" alt="%s"></span>',
            $class,
            htmlspecialchars($src, ENT_QUOTES, 'UTF-8'),
            htmlspecialchars($altText, ENT_QUOTES, 'UTF-8')
        );
    }

    return sprintf(
        '<span class="%s">%s</span>',
        $class,
        htmlspecialchars($fallbackText, ENT_QUOTES, 'UTF-8')
    );
}

function profilePhotoUpload(string $fieldName, string $filePrefix, ?string $currentPath = null): ?string
{
    if (!isset($_FILES[$fieldName]) || !is_array($_FILES[$fieldName])) {
        return $currentPath;
    }

    $file = $_FILES[$fieldName];
    $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);

    if ($error === UPLOAD_ERR_NO_FILE) {
        return $currentPath;
    }

    if ($error !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Profile picture upload failed. Please choose another image.');
    }

    $size = (int) ($file['size'] ?? 0);
    if ($size <= 0 || $size > 2 * 1024 * 1024) {
        throw new RuntimeException('Profile picture must be 2 MB or smaller.');
    }

    $tmpPath = (string) ($file['tmp_name'] ?? '');
    $imageInfo = $tmpPath !== '' ? @getimagesize($tmpPath) : false;
    if ($imageInfo === false) {
        throw new RuntimeException('Profile picture must be a valid image file.');
    }

    $extensions = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];
    $mime = (string) ($imageInfo['mime'] ?? '');

    if (!isset($extensions[$mime])) {
        throw new RuntimeException('Profile picture must be JPG, PNG, or WEBP.');
    }

    $uploadDir = __DIR__ . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'profile_photos';
    if (!is_dir($uploadDir) && !mkdir($uploadDir, 0775, true) && !is_dir($uploadDir)) {
        throw new RuntimeException('Unable to prepare profile picture upload folder.');
    }

    $safePrefix = preg_replace('/[^A-Za-z0-9_-]+/', '-', trim($filePrefix)) ?: 'profile';
    $fileName = $safePrefix . '-' . bin2hex(random_bytes(8)) . '.' . $extensions[$mime];
    $destination = $uploadDir . DIRECTORY_SEPARATOR . $fileName;

    if (!move_uploaded_file($tmpPath, $destination)) {
        throw new RuntimeException('Unable to save profile picture.');
    }

    return 'uploads/profile_photos/' . $fileName;
}
