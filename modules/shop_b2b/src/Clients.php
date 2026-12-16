<?php
declare(strict_types=1);

namespace AgeCMS\Modules\shop_b2b;

use AgeCMS\{AntiSpam, Database, ModuleRequest, Scheduler, Security, ValidationException};
use PDO;
use PDOException;

/**
 * Клиенты и их вход. Клиент сайта это НЕ пользователь ядра: у пользователей ядра есть доступ в админку.
 * Сессия: случайный токен в cookie модуля, в базе только его хеш.
 */
final class Clients
{
    private const SESSION = 14 * 86400;
    private const MAX_FAILS = 5;
    private const FAIL_WINDOW = 900;
    private const RESET = 3600;

    public static function create(string $email, string $password, string $company, string $inn = '', string $group = '', string $phone = '', int $referrer = 0): int
    {
        $email = self::email($email);
        $company = trim($company);
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || strlen($email) > 120) {
            throw new ValidationException(['Проверьте адрес почты']);
        }
        self::checkPassword($password);
        if ($company === '' || mb_strlen($company) > 150) {
            throw new ValidationException(['Напишите название компании или имя']);
        }
        if ($inn !== '' && preg_match('/^(\d{10}|\d{12})$/', $inn) !== 1) {
            throw new ValidationException(['ИНН: 10 или 12 цифр']);
        }
        if ($group !== '' && !Catalog::groupValid($group)) {
            throw new ValidationException(['Группа цен: латиница, цифры, _ и -, до 30 знаков']);
        }
        $phone = $phone === '' ? '' : self::phone($phone);
        $hash = password_hash($password, PASSWORD_DEFAULT);
        try {
            return Database::write(static function (PDO $pdo) use ($email, $hash, $company, $inn, $group, $phone, $referrer): int {
                $pdo->prepare('INSERT INTO mod_shop_b2b_clients (email, password_hash, company, phone, inn, price_group, ref_code, referrer_id, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
                    ->execute([$email, $hash, $company, $phone, $inn, $group, bin2hex(random_bytes(5)), $referrer, ag_now()]);
                return (int)$pdo->lastInsertId();
            });
        } catch (PDOException $e) {
            if ((string)$e->getCode() === '23000') {
                throw new ValidationException(['С этой почтой кабинет не создать. Если он уже есть, войдите']);
            }
            throw $e;
        }
    }

    /** Токен новой сессии или null. Ответ одинаковый для неверной почты, неверного пароля, блокировки и лимита попыток. */
    public static function login(string $email, string $password): ?string
    {
        $email = self::email($email);
        $bucket = 'shop_b2b:login:' . substr(hash('sha256', $email), 0, 32);
        if (AntiSpam::count($bucket, self::FAIL_WINDOW) >= self::MAX_FAILS) {
            return null;
        }
        $client = Database::row('SELECT id, password_hash, blocked FROM mod_shop_b2b_clients WHERE email = ?', [$email]);
        // Без клиента тоже считаем хеш: время ответа не выдаёт, есть ли такая почта.
        $valid = $client !== null ? password_verify($password, (string)$client['password_hash']) : (password_hash($password, PASSWORD_DEFAULT) === '');
        if (!$valid || (int)$client['blocked'] === 1) {
            AntiSpam::hit($bucket);
            return null;
        }
        AntiSpam::clear($bucket);
        return self::startSession((int)$client['id']);
    }

    public static function startSession(int $clientId): string
    {
        $token = Security::token();
        Database::write(static function (PDO $pdo) use ($token, $clientId): void {
            $pdo->prepare('DELETE FROM mod_shop_b2b_sessions WHERE expires_at < ?')->execute([time()]);
            $pdo->prepare('INSERT INTO mod_shop_b2b_sessions (token_hash, client_id, expires_at) VALUES (?, ?, ?)')
                ->execute([Security::hashToken($token), $clientId, time() + self::SESSION]);
        });
        return $token;
    }

    public static function sessionTtl(): int
    {
        return self::SESSION;
    }

    /** Кто вошёл. Блокировка действует сразу, не дожидаясь конца сессии. @return array<string,mixed>|null */
    public static function current(ModuleRequest $request): ?array
    {
        $token = $request->cookie('sid');
        return $token === '' ? null : Database::row('SELECT c.* FROM mod_shop_b2b_sessions s
            JOIN mod_shop_b2b_clients c ON c.id = s.client_id WHERE s.token_hash = ? AND s.expires_at > ? AND c.blocked = 0', [Security::hashToken($token), time()]);
    }

    public static function logout(ModuleRequest $request): void
    {
        $hash = Security::hashToken($request->cookie('sid'));
        Database::write(static fn(PDO $pdo) => $pdo->prepare('DELETE FROM mod_shop_b2b_sessions WHERE token_hash = ?')->execute([$hash]));
    }

    public static function update(int $id, string $group, bool $blocked): void
    {
        if ($group !== '' && !Catalog::groupValid($group)) {
            throw new ValidationException(['Группа цен: латиница, цифры, _ и -, до 30 знаков']);
        }
        Database::write(static fn(PDO $pdo) => $pdo->prepare('UPDATE mod_shop_b2b_clients SET price_group = ?, blocked = ? WHERE id = ?')->execute([$group, (int)$blocked, $id]));
    }

    // Восстановление пароля

    /** Просьба о новом пароле. Ответ одинаковый для любой почты; письмо уходит отдельной задачей, поэтому и время ответа одинаковое. */
    public static function askReset(string $email): void
    {
        $email = self::email($email);
        $bucket = 'shop_b2b:reset:' . substr(hash('sha256', $email), 0, 32);
        $id = Database::value('SELECT id FROM mod_shop_b2b_clients WHERE email = ? AND blocked = 0', [$email]);
        if ($id && AntiSpam::rateLimit($bucket, 3, 3600)) {
            Scheduler::at('shop_b2b', 'reset:' . $id, 'reset', time(), ['client' => (int)$id], ['expires_in' => self::RESET]);
        }
    }

    /** Одноразовый ключ на час. В базе только его хеш, прежние ключи клиента перестают работать. */
    public static function resetToken(int $id): string
    {
        $token = Security::token();
        Database::write(static function (PDO $pdo) use ($token, $id): void {
            $pdo->prepare('DELETE FROM mod_shop_b2b_resets WHERE client_id = ? OR expires_at < ?')->execute([$id, time()]);
            $pdo->prepare('INSERT INTO mod_shop_b2b_resets (token_hash, client_id, expires_at) VALUES (?, ?, ?)')->execute([Security::hashToken($token), $id, time() + self::RESET]);
        });
        return $token;
    }

    /** Новый пароль по ключу из письма. Все открытые сеансы клиента закрываются. */
    public static function reset(string $token, string $password): void
    {
        self::checkPassword($password);
        $hash = password_hash($password, PASSWORD_DEFAULT);
        Database::write(static function (PDO $pdo) use ($token, $hash): void {
            $row = Database::row('SELECT r.client_id, c.email FROM mod_shop_b2b_resets r JOIN mod_shop_b2b_clients c ON c.id = r.client_id WHERE r.token_hash = ? AND r.expires_at > ? AND c.blocked = 0', [Security::hashToken($token), time()])
                ?? throw new ValidationException(['Ссылка устарела или уже использована. Запросите новую']);
            $pdo->prepare('UPDATE mod_shop_b2b_clients SET password_hash = ? WHERE id = ?')->execute([$hash, $row['client_id']]);
            $pdo->prepare('DELETE FROM mod_shop_b2b_resets WHERE client_id = ?')->execute([$row['client_id']]);
            $pdo->prepare('DELETE FROM mod_shop_b2b_sessions WHERE client_id = ?')->execute([$row['client_id']]);
        });
    }

    /** Телефон в виде +79991234567. */
    public static function phone(string $phone): string
    {
        $digits = (string)preg_replace('/\D+/', '', $phone);
        if (strlen($digits) === 11 && $digits[0] === '8') {
            $digits = '7' . substr($digits, 1);
        } elseif (strlen($digits) === 10) {
            $digits = '7' . $digits;
        }
        if (strlen($digits) < 11 || strlen($digits) > 15) {
            throw new ValidationException(['Проверьте номер телефона']);
        }
        return '+' . $digits;
    }

    private static function checkPassword(string $password): void
    {
        if (mb_strlen($password) < 10 || strlen($password) > 72) {
            throw new ValidationException(['Пароль: от 10 знаков']);
        }
    }

    private static function email(string $email): string
    {
        return mb_strtolower(trim($email));
    }
}
