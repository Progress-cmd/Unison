<?php

namespace App\Subsonic\Security;

use App\Account\Entity\User;
use App\Account\Repository\UserRepository;
use App\Subsonic\Service\Envelope;
use App\Subsonic\SubsonicException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\CustomCredentials;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;

// The music apps, on /rest: each request carries the name of the account (e-mail or username) and
// the proof of its app password. No session, no cookie.
final class SubsonicAuthenticator extends AbstractAuthenticator
{
    public function __construct(
        private readonly UserRepository $userRepository,
        private readonly AppPassword $appPassword,
    ) {}

    public function supports(Request $request): ?bool
    {
        // The one question an app may ask before logging in (see security.yaml).
        return !str_starts_with($request->getPathInfo(), '/rest/getOpenSubsonicExtensions');
    }

    public function authenticate(Request $request): Passport
    {
        // In the address, or in the body (« formPost »).
        $read = fn (string $name): ?string => $request->query->get($name) ?? $request->request->get($name);
        $name = (string) $read('u');

        return new Passport(
            new UserBadge($name, fn (string $name): ?User => $this->userRepository->findOneBy(['email' => $name])
                ?? $this->userRepository->findOneBy(['username' => $name])),
            new CustomCredentials(
                fn (array $proof, User $user): bool => $this->appPassword->accepts($user, ...$proof),
                [$read('t'), $read('s'), $read('p')],
            ),
        );
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        return null;
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        return Envelope::error(SubsonicException::WRONG_CREDENTIALS, $exception instanceof CustomUserMessageAccountStatusException
            ? $exception->getMessageKey()
            : 'Identifiant ou mot de passe incorrect. Le mot de passe est celui créé dans Unison : Compte, « Applications ».');
    }
}
