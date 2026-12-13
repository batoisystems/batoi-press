<?php
declare(strict_types=1);

namespace Batoi\Press\Application;

use Batoi\Press\Core\Config;
use Batoi\Press\Core\FileStore;
use Batoi\Press\Core\HtmlContent;
use Batoi\Press\Content\PageRepository;
use Batoi\Press\Content\PublicationState;
use Batoi\Press\Core\Request;
use Batoi\Press\Core\Response;
use Batoi\Press\Security\RateLimiter;
use Batoi\Press\Security\SecretStore;
use RuntimeException;

final class ContactController
{
    public const LIMITS = ['name' => 120, 'email' => 254, 'subject' => 160, 'message' => 10000];
    private const SENT_MESSAGE = 'Thank you. Your message has been sent.';

    public function __construct(private readonly Config $config)
    {
    }

    public function submit(Request $request, ?\Closure $renderForm = null): Response
    {
        $pages = new PageRepository($this->config->paths(), new FileStore(), new HtmlContent());
        $page = $pages->findBySlug($request->input('contact_page', 'contact') ?: 'contact');
        if ($page !== null && (!PublicationState::isPublic($page) || ($page['template'] ?? '') !== 'contact')) $page = null;
        $returnPath = $page === null ? '/contact'
            : (($page['slug'] ?? '') === ($this->config->site()['homepage'] ?? 'home') ? '/' : $pages->publicPath($page));
        $failure = function (array $errors, int $status, array $values = []) use ($page, $renderForm, $returnPath): Response {
            $contact = ['errors' => $errors, 'values' => $values];
            $response = $page !== null && $renderForm !== null
                ? $renderForm($page, $contact, $status)
                : $this->result($contact, $status, $returnPath);
            return $response->withHeader('Cache-Control', 'private, no-store')->withHeader('Referrer-Policy', 'no-referrer');
        };

        $ip = (string)($request->server['REMOTE_ADDR'] ?? 'unknown');
        $limiter = new RateLimiter($this->config->paths(), 5, 600);
        $key = 'contact:' . $ip;
        if (!$limiter->consume($key)) {
            return $failure(['_form' => 'Too many contact attempts. Please wait and try again.'], 429);
        }
        $sent = static fn(): Response => Response::redirect($returnPath . '?contact=sent#bp-contact-feedback', 303)
            ->withHeader('Cache-Control', 'private, no-store');
        if ($this->posted($request, 'website') !== '') return $sent();

        $values = $errors = [];
        foreach (self::LIMITS as $field => $limit) {
            $value = str_replace(["\r\n", "\r"], "\n", $this->posted($request, $field));
            // Bound reflected values even when a client submits more than maxlength permits.
            $values[$field] = substr($value, 0, 4 * $limit);
            if (preg_match('/\A.{0,' . $limit . '}\z/su', $value) !== 1) {
                $errors[$field] = ucfirst($field) . ' must be valid text of at most ' . number_format($limit) . ' characters.';
            }
        }
        if ($values['name'] === '') $errors['name'] = 'Enter your name.';
        if (!isset($errors['email']) && !filter_var($values['email'], FILTER_VALIDATE_EMAIL)) $errors['email'] = 'Enter a valid email address.';
        if ($values['message'] === '') $errors['message'] = 'Enter your message.';
        if ($errors !== []) return $failure($errors, 422, $values);

        $integrations = $this->config->integrations();
        if (!$this->verifyRecaptcha($this->posted($request, 'g-recaptcha-response'), $ip, $integrations, 'contact')) {
            return $failure(['_form' => 'Human verification failed. Please try again.'], 422, $values);
        }
        try {
            (new MailerService($this->config->paths(), $integrations))->sendContact(
                $values['name'], $values['email'], $values['subject'] !== '' ? $values['subject'] : 'Website contact from ' . $values['name'], $values['message']
            );
        } catch (RuntimeException) {
            HealthOperations::countForm($this->config->paths(), 'failed');
            // Provider errors can contain private transport details. Record only
            // safe correlation metadata, never the exception, token or enquiry.
            try {
                (new \Batoi\Press\Core\AuditLog($this->config->paths(), new FileStore()))->record(
                    'public', 'contact.delivery_failed', '/contact/submit', '', 'failed',
                    ['request_id' => $request->requestId]
                );
            } catch (RuntimeException) {
                // Logging failure must not expose the original provider error.
            }
            return $failure(['_form' => 'We could not send your message. Please try again later. Reference: ' . $request->requestId], 503, $values);
        }
        HealthOperations::countForm($this->config->paths(), 'accepted', 'sent');
        return $sent();
    }

    public function verifyHuman(Request $request): bool
    {
        return $this->verifyRecaptcha($request->input('g-recaptcha-response'), (string)($request->server['REMOTE_ADDR'] ?? 'unknown'), $this->config->integrations(), 'form_submit');
    }

    private function posted(Request $request, string $key): string
    {
        $value = $request->post[$key] ?? '';
        if (!is_string($value)) return '';
        return preg_replace('/^\s+|\s+$/u', '', $value) ?? trim($value);
    }

    private function verifyRecaptcha(string $token, string $ip, array $config, string $action): bool
    {
        $encryptedSecret = (string)($config['recaptcha_secret_key'] ?? '');
        $siteKey = trim((string)($config['recaptcha_site_key'] ?? ''));
        if ($encryptedSecret === '' || $siteKey === '') {
            return $encryptedSecret === '' && $siteKey === '';
        }
        if ($token === '' || !function_exists('curl_init')) {
            return false;
        }
        try {
            $secret = (new SecretStore($this->config->paths()))->decrypt($encryptedSecret);
        } catch (RuntimeException) {
            return false;
        }
        $handle = curl_init('https://www.google.com/recaptcha/api/siteverify');
        if ($handle === false) return false;
        if (!curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_POST => true, CURLOPT_POSTFIELDS => ['secret' => $secret, 'response' => $token, 'remoteip' => $ip]])) {
            curl_close($handle);
            return false;
        }
        $response = curl_exec($handle);
        $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);
        $decoded = $status === 200 && is_string($response) ? json_decode($response, true) : null;
        return Recaptcha::accepts($decoded, Recaptcha::version($config), $action, (string)($this->config->site()['base_url'] ?? ''));
    }

    public static function feedback(array $contact): string
    {
        $errors = $contact['errors'] ?? [];
        $marker = 'id="bp-contact-feedback" data-bp-contact-feedback tabindex="-1" autofocus';
        if ($errors === []) {
            return ($contact['status'] ?? '') === 'sent' ? '<p class="bp-notice" role="status" ' . $marker . '>' . self::SENT_MESSAGE . '</p>' : '';
        }
        if (isset($errors['_form'])) return '<p class="bp-error" role="alert" ' . $marker . '>' . self::escape($errors['_form']) . '</p>';

        $items = '';
        foreach ($errors as $message) $items .= '<li>' . self::escape($message) . '</li>';
        return '<div class="bp-error" role="alert" ' . $marker . '><p>Check the following fields and submit again.</p><ul>' . $items . '</ul></div>';
    }

    public static function withFeedback(string $html, array $contact): string
    {
        if (str_contains($html, 'data-bp-contact-feedback')) return $html;
        $feedback = self::feedback($contact);
        $legacy = '<p class="bp-notice" role="status">' . self::SENT_MESSAGE . '</p>';
        return $feedback !== '' && str_contains($html, $legacy) ? str_replace($legacy, $feedback, $html) : $feedback . $html;
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function result(array $contact, int $status, string $returnPath): Response
    {
        $url = function_exists('bp_url') ? \bp_url($returnPath) : $returnPath;
        return Response::html('<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Contact</title></head><body><main><h1>Contact</h1>'
            . self::feedback($contact) . '<p><a href="' . self::escape($url) . '">Return to contact page</a></p></main></body></html>', $status);
    }
}
