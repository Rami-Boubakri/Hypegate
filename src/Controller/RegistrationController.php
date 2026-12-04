<?php

namespace App\Controller;

use App\Entity\User;
use App\Form\RegistrationFormType;
use App\Repository\UserRepository;
use App\Security\EmailVerifier;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;
use SymfonyCasts\Bundle\VerifyEmail\Exception\VerifyEmailExceptionInterface;

class RegistrationController extends AbstractController
{
    public function __construct(private EmailVerifier $emailVerifier)
    {
    }

    #[Route('/register', name: 'app_register')]
    public function register(Request $request, UserPasswordHasherInterface $userPasswordHasher, EntityManagerInterface $entityManager, RateLimiterFactory $registrationLimiter): Response
    {
        if ($this->getUser()) {
            return $this->redirectToRoute('app_home');
        }

        $user = new User();
        $form = $this->createForm(RegistrationFormType::class, $user);
        $form->handleRequest($request);

        // Limit account creation per IP address (config/packages/rate_limiter.yaml).
        $limiter = $registrationLimiter->create($request->getClientIp() ?? 'unknown');

        if ($form->isSubmitted() && 0 === $limiter->consume(0)->getRemainingTokens()) {
            $this->addFlash('warning', 'Too many accounts were created from your network. Please try again later.');

            return $this->render('registration/register.html.twig', [
                'registrationForm' => $form,
            ], new Response(status: Response::HTTP_TOO_MANY_REQUESTS));
        }

        if ($form->isSubmitted() && $form->isValid()) {
            $limiter->consume(1);

            /** @var string $plainPassword */
            $plainPassword = $form->get('plainPassword')->getData();

            // encode the plain password
            $user->setPassword($userPasswordHasher->hashPassword($user, $plainPassword));

            $entityManager->persist($user);
            $entityManager->flush();

            // generate a signed url and email it to the user
            $this->emailVerifier->sendRegistrationConfirmation($user);

            $this->addFlash('success', 'Your account was created. Check your inbox and click the link to confirm your email, it will sign you in.');

            return $this->redirectToRoute('app_login');
        }

        return $this->render('registration/register.html.twig', [
            'registrationForm' => $form,
        ]);
    }

    #[Route('/verify/email', name: 'app_verify_email')]
    public function verifyUserEmail(Request $request, TranslatorInterface $translator, UserRepository $userRepository, Security $security): Response
    {
        $currentUser = $this->getUser();

        // The signed link carries the user id. Older links without it still work
        // for the signed-in user.
        $id = $request->query->get('id');
        $user = null !== $id ? $userRepository->find($id) : $currentUser;

        if (!$user instanceof User) {
            $this->addFlash('verify_email_error', 'The link to verify your email is invalid. Please request a new link.');

            return $this->redirectToRoute(null === $currentUser ? 'app_login' : 'app_home');
        }

        $wasVerified = $user->isVerified();

        // Validates the signature, the expiry and that the link belongs to this
        // user (id + email), then sets User::isVerified=true and persists.
        try {
            $this->emailVerifier->handleEmailConfirmation($request, $user);
        } catch (VerifyEmailExceptionInterface $exception) {
            $this->addFlash('verify_email_error', $translator->trans($exception->getReason(), [], 'VerifyEmailBundle'));

            return $this->redirectToRoute(null === $currentUser ? 'app_login' : 'app_home');
        }

        // Already signed in (as this user or as someone else): keep the session.
        if (null !== $currentUser) {
            $this->addFlash('success', $currentUser === $user || $currentUser->getUserIdentifier() === $user->getUserIdentifier()
                ? 'Your email address has been verified.'
                : 'The email address of that account has been verified. You are still signed in as '.$currentUser->getUserIdentifier().'.');

            return $this->redirectToRoute('app_home');
        }

        // Sign the user in straight from the link, but only the first time
        // (the link must not become a reusable login link) and never for a
        // disabled account.
        if ($wasVerified || !$user->isEnabled()) {
            $this->addFlash('success', 'Your email address has been verified. Please sign in.');

            return $this->redirectToRoute('app_login');
        }

        $security->login($user, 'form_login', 'main');
        $this->addFlash('success', 'Your email address has been verified. Welcome to Hypegate!');

        return $this->redirectToRoute('app_home');
    }

    #[Route('/verify/resend', name: 'app_verify_resend', methods: ['POST'])]
    public function resendVerification(Request $request, RateLimiterFactory $verificationResendLimiter): Response
    {
        $this->denyAccessUnlessGranted('IS_AUTHENTICATED');

        if (!$this->isCsrfTokenValid('resend_verification', $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        /** @var User $user */
        $user = $this->getUser();

        if ($user->isVerified()) {
            $this->addFlash('info', 'Your email is already verified.');

            return $this->redirectToRoute('app_home');
        }

        $limiter = $verificationResendLimiter->create((string) $user->getId());
        if (!$limiter->consume()->isAccepted()) {
            $this->addFlash('warning', 'Too many verification emails requested. Please try again later.');

            return $this->redirectToRoute('app_home');
        }

        $this->emailVerifier->sendRegistrationConfirmation($user);

        $this->addFlash('success', 'A new verification email has been sent.');

        return $this->redirectToRoute('app_home');
    }
}