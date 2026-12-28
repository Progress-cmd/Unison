<?php

namespace App\Subsonic\Security;

use App\Account\Entity\User;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

// The password a music app (Tempus…) logs in with, apart from the account's own.
//
// The API's login is old: the app sends md5(password + salt), so the server must know the password
// itself, not a hash of it. Hence a separate one: drawn at random, it opens nothing but the API, and
// is replaced or removed at will. It's kept encrypted with a key made from APP_SECRET: a copy of the
// database alone doesn't give it away.
final class AppPassword
{
    // Neither 0/o nor 1/l/i: it's typed by hand on a phone.
    private const LETTERS = 'abcdefghjkmnpqrstuvwxyz23456789';

    private readonly string $key;

    public function __construct(#[Autowire('%kernel.secret%')] #[\SensitiveParameter] string $secret)
    {
        $this->key = hash_hkdf('sha256', $secret, SODIUM_CRYPTO_SECRETBOX_KEYBYTES, 'subsonic-app-password');
    }

    // Gives the account a new password (the old one stops working) and returns it, to be shown once.
    // 16 letters among 31, about 79 bits: no one finds it by trying.
    public function renew(User $user): string
    {
        $password = (new \Random\Randomizer())->getBytesFromString(self::LETTERS, 16);
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        $user->setAppPassword(base64_encode($nonce.sodium_crypto_secretbox($password, $nonce, $this->key)));

        return $password;
    }

    // The API's two ways: a token and its salt, or the password (as is, or « enc: » and its hexadecimal).
    public function accepts(User $user, ?string $token, ?string $salt, #[\SensitiveParameter] ?string $password): bool
    {
        $expected = $this->read($user);

        if (null === $expected) {
            return false;
        }

        if (null !== $token && null !== $salt) {
            return hash_equals(md5($expected.$salt), strtolower($token));
        }

        if (null !== $password && str_starts_with($password, 'enc:')) {
            $password = @hex2bin(substr($password, 4)) ?: '';
        }

        return null !== $password && hash_equals($expected, $password);
    }

    // Null: no password, or APP_SECRET has changed since (a new one has to be made).
    private function read(User $user): ?string
    {
        $data = base64_decode((string) $user->getAppPassword(), true);

        if (false === $data || strlen($data) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return null;
        }

        $password = sodium_crypto_secretbox_open(
            substr($data, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($data, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            $this->key,
        );

        return false === $password ? null : $password;
    }
}
