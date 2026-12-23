<?php

declare(strict_types=1);

// Older CallEarth versions inserted private drafts directly into users.
const CALLEARTH_LEGACY = "type = 'draf' AND role = 'user' AND status_share = 'private'
    AND COALESCE(password, '') = '' AND COALESCE(email, '') = '' AND TRIM(phone) <> ''";

function callearth_phone_sql(): string
{
    return "REGEXP_REPLACE(REGEXP_REPLACE(phone, '[^0-9]', ''), '^00', '')";
}

function callearth_duplicate(PDO $pdo, string $email, string $digits, int $excludeUser = 0, int $excludeRequest = 0): ?string
{
    $phoneSql = callearth_phone_sql();
    $stmt = $pdo->prepare("
        SELECT MAX(email_match), MAX(phone_match) FROM (
            SELECT MAX(LOWER(TRIM(email)) = LOWER(?) AND TRIM(email) <> '') AS email_match,
                   MAX({$phoneSql} = ?) AS phone_match FROM users WHERE id <> ?
            UNION ALL
            SELECT MAX(email = ?), MAX(phone_digits = ?) FROM callearth_pending WHERE id <> ?
        ) matches_found
    ");
    $stmt->execute([$email, $digits, $excludeUser, $email, $digits, $excludeRequest]);
    [$emailExists, $phoneExists] = $stmt->fetch(PDO::FETCH_NUM);
    if ($emailExists && $phoneExists) return 'duplicate_both';
    if ($emailExists) return 'duplicate_email';
    return $phoneExists ? 'duplicate_phone' : null;
}

function callearth_review(PDO $pdo, int $id, bool $legacy, bool $approve): void
{
    $pdo->beginTransaction();
    try {
        $source = $legacy ? 'users WHERE id = ? AND ' . CALLEARTH_LEGACY : 'callearth_pending WHERE id = ?';
        $stmt = $pdo->prepare("SELECT name, email, phone, lang, created_at FROM {$source} FOR UPDATE");
        $stmt->execute([$id]);
        $contact = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$contact) {
            throw new RuntimeException('Liên hệ không còn chờ duyệt.');
        }
        if ($approve) {
            $digits = preg_replace('/^00/', '', preg_replace('/[^0-9]/', '', $contact['phone']));
            if (callearth_duplicate($pdo, (string) $contact['email'], $digits, $legacy ? $id : 0, $legacy ? 0 : $id)) {
                throw new RuntimeException('Email hoặc số điện thoại đã tồn tại. Không thể duyệt.');
            }
            if (!$legacy) {
                $pdo->prepare("INSERT INTO users (name, email, phone, lang, created_at, role, status_share, type)
                    VALUES (:name, :email, :phone, :lang, :created_at, 'user', 'private', 'normal')")->execute($contact);
            }
        }
        if ($legacy) {
            // Legacy rows have no source key. Preserve them even when rejected.
            $pdo->prepare("UPDATE users SET type = ? WHERE id = ?")
                ->execute([$approve ? 'normal' : 'callearth_rejected', $id]);
        } else {
            $pdo->prepare("DELETE FROM callearth_pending WHERE id = ?")->execute([$id]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}
