<?php
namespace ExpressAltText\Ai;

/**
 * Turns a provider's error response into a ProviderException.
 *
 * Providers use HTTP 429 both for "wait a few seconds" and for "out of
 * credit", so the response body has to be read as well as the status.
 */
class ErrorClassifier
{
    public static function classify(
        string $provider,
        int $status,
        string $body,
        ?string $retryAfter = null,
        ?int $now = null
    ): ProviderException {
        $now = $now ?? time();
        $data = json_decode($body, true);
        // Gemini can wrap the error object in a list.
        if (is_array($data) && isset($data[0]['error'])) {
            $data = $data[0];
        }
        $error = is_array($data) ? ($data['error'] ?? []) : [];
        if (is_string($error)) {
            $error = ['message' => $error];
        }
        $message = is_scalar($error['message'] ?? null) ? (string) $error['message'] : '';
        $type = is_scalar($error['type'] ?? null) ? (string) $error['type'] : '';
        $code = is_scalar($error['code'] ?? null) ? (string) $error['code'] : '';
        $detail = is_array($error['details'] ?? null) && is_scalar($error['details']['error_code'] ?? null)
            ? (string) $error['details']['error_code'] : '';
        $text = 'HTTP ' . $status . ($message !== '' ? ': ' . mb_substr($message, 0, 400) : '');

        // Claude: monthly cap (429) or a limit the account owner set (400).
        if ($detail === 'enforced_spend_limit_reached'
            || stripos($message, 'You have reached your specified') === 0) {
            return new ProviderException(ProviderException::LIMIT, $text,
                self::statedDate($message, $now) ?? self::nextMonth($now));
        }
        if ($status === 402
            || $type === 'billing_error'
            || $type === 'insufficient_quota'
            || in_array($code, ['insufficient_quota', 'credit_balance_exhausted',
                'project_spend_limit_exceeded', 'organization_spend_limit_exceeded'], true)
            || stripos($message, 'credit balance is too low') !== false) {
            return new ProviderException(ProviderException::BILLING, $text);
        }
        if ($status === 429 || ($status === 503 && $retryAfter !== null)) {
            if ($provider === 'gemini' && preg_match('/PerDay/i', $body)) {
                return new ProviderException(ProviderException::LIMIT, $text, self::nextPacificMidnight($now));
            }
            return new ProviderException(ProviderException::LIMIT, $text,
                self::retryTime($retryAfter, $body, $now));
        }
        if (in_array($status, [401, 403, 404], true) || stripos($message, 'API key not valid') !== false) {
            return new ProviderException(ProviderException::CONFIG, $text);
        }
        if ($status === 408 || $status >= 500) {
            return new ProviderException(ProviderException::TRANSIENT, $text);
        }
        return new ProviderException(ProviderException::IMAGE, $text);
    }

    private static function retryTime(?string $retryAfter, string $body, int $now): ?int
    {
        if ($retryAfter !== null && is_numeric($retryAfter)) {
            return $now + max(1, (int) ceil((float) $retryAfter));
        }
        if ($retryAfter !== null && ($time = strtotime($retryAfter)) !== false) {
            return max($now + 1, $time);
        }
        // Gemini: "retryDelay": "34s" or "Please retry in 34.07s".
        if (preg_match('/"retryDelay"\s*:\s*"([\d.]+)s"/', $body, $match)
            || preg_match('/retry in ([\d.]+)s/i', $body, $match)) {
            return $now + max(1, (int) ceil((float) $match[1]));
        }
        return null;
    }

    private static function statedDate(string $message, int $now): ?int
    {
        if (preg_match('/(\d{4}-\d{2}-\d{2})(?: at (\d{2}:\d{2}))?/', $message, $match)) {
            $time = strtotime($match[1] . ' ' . ($match[2] ?? '00:00') . ' UTC');
            if ($time !== false && $time > $now) {
                return $time;
            }
        }
        return null;
    }

    private static function nextMonth(int $now): int
    {
        return (new \DateTimeImmutable('@' . $now))->modify('first day of next month midnight')->getTimestamp();
    }

    private static function nextPacificMidnight(int $now): int
    {
        // One minute later, so a small clock difference does not hit the old quota.
        return (new \DateTimeImmutable('@' . $now))
            ->setTimezone(new \DateTimeZone('America/Los_Angeles'))
            ->modify('tomorrow')->getTimestamp() + 60;
    }
}
