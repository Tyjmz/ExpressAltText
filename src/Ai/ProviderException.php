<?php
namespace ExpressAltText\Ai;

/**
 * A provider call failed. The kind tells the job what to do next.
 */
class ProviderException extends \RuntimeException
{
    /** Usage limit. Wait until resumeAt, or back off when it is null. */
    const LIMIT = 'limit';
    /** Out of credit or over a spend limit. A person has to act. */
    const BILLING = 'billing';
    /** Wrong key, model or address. A person has to act. */
    const CONFIG = 'config';
    /** Temporary server or network problem. Worth another try. */
    const TRANSIENT = 'transient';
    /** Only this image is affected. */
    const IMAGE = 'image';

    private $kind;
    private $resumeAt;

    public function __construct(string $kind, string $message, ?int $resumeAt = null)
    {
        parent::__construct($message);
        $this->kind = $kind;
        $this->resumeAt = $resumeAt;
    }

    public function getKind(): string
    {
        return $this->kind;
    }

    /** Unix time at which the provider accepts requests again, if it said so. */
    public function getResumeAt(): ?int
    {
        return $this->resumeAt;
    }
}
