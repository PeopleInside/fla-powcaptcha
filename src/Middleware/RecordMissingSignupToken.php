<?php

namespace PeopleInside\PowCaptcha\Middleware;

use Flarum\Foundation\ValidationException;
use Flarum\Http\RequestUtil;
use Flarum\Locale\Translator;
use PeopleInside\PowCaptcha\Service\PowSettings;
use PeopleInside\PowCaptcha\Service\PowTokenVerifier;
use PeopleInside\PowCaptcha\Support\CaptchaTokenExtractor;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Flarum 2.x: verifies the sign-up PoW here, before any middleware appended by other
 * extensions (e.g. fof/anti-spam), so that EVERY guest attempt is checked and logged.
 * The verified token is flagged on the request, so the field rule does not verify it
 * a second time (tokens are single use).
 */
class RecordMissingSignupToken implements MiddlewareInterface
{
    public const VERIFIED_ATTRIBUTE = 'powcaptcha.verifiedToken';

    public function __construct(
        private readonly PowSettings $settings,
        private readonly PowTokenVerifier $verifier,
        private readonly Translator $translator
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if ($request->getAttribute('routeName') !== 'users.create'
            || $request->getMethod() !== 'POST'
            || ! $this->settings->enabledFor('signup')
        ) {
            return $handler->handle($request);
        }

        $body = $request->getParsedBody();
        $body = is_array($body) ? $body : [];

        if (CaptchaTokenExtractor::usesOAuthRegistrationToken($body) || $this->actorIsAdmin($request)) {
            return $handler->handle($request);
        }

        $token = CaptchaTokenExtractor::fromRegistrationData($body);

        $result = CaptchaTokenExtractor::honeypotValue($body) !== ''
            ? $this->verifier->rejectHoneypot('signup', $request)
            : $this->verifier->verify($token, 'signup', $request, CaptchaTokenExtractor::behaviorValue($body));

        if (! $result->ok) {
            throw new ValidationException([
                'captchaToken' => $this->translator->trans('peopleinside-powcaptcha.validation.pow_captcha'),
            ]);
        }

        return $handler->handle($request->withAttribute(self::VERIFIED_ATTRIBUTE, $token));
    }

    private function actorIsAdmin(ServerRequestInterface $request): bool
    {
        try {
            return RequestUtil::getActor($request)->isAdmin();
        } catch (\Throwable $e) {
            return false;
        }
    }
}
