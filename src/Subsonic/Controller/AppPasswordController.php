<?php

namespace App\Subsonic\Controller;

use App\Account\Entity\User;
use App\Subsonic\Security\AppPassword;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;

// « Applications », on the account page: the password the music apps log in with.
final class AppPasswordController extends AbstractController
{
    // The new password, until the account page has shown it.
    public const SHOWN_ONCE = 'app_password';

    #[Route('/account/app-password', name: 'app_app_password', methods: ['POST'])]
    #[IsCsrfTokenValid('app_password', '_csrf_token')]
    public function renew(Request $request, #[CurrentUser] User $user, AppPassword $appPassword, EntityManagerInterface $em): Response
    {
        $password = $appPassword->renew($user);
        $em->flush();

        $request->getSession()->set(self::SHOWN_ONCE, $password);

        return $this->redirectToRoute('app_account', ['_fragment' => 'applications']);
    }

    #[Route('/account/app-password/remove', name: 'app_app_password_remove', methods: ['POST'])]
    #[IsCsrfTokenValid('app_password', '_csrf_token')]
    public function remove(#[CurrentUser] User $user, EntityManagerInterface $em): Response
    {
        $user->setAppPassword(null);
        $em->flush();

        $this->addFlash('success', 'Mot de passe d\'application supprimé : les applications n\'ont plus accès à ton compte.');

        return $this->redirectToRoute('app_account');
    }
}
