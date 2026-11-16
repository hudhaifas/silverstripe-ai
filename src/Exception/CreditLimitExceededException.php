<?php

namespace Hudhaifas\AI\Exception;

use SilverStripe\Control\HTTPResponse;
use SilverStripe\Control\HTTPResponse_Exception;

/**
 * Exception thrown when a user exceeds their AI credit limit.
 *
 * HTTP Status: 402 Payment Required
 */
class CreditLimitExceededException extends HTTPResponse_Exception {
    /**
     * The callers pass the credit balance and the cost after the message. Taking them as the status code turned a
     * balance such as 3 into an invalid HTTP status, so they have their own parameters and the status is always 402.
     */
    public function __construct(
        string $message = 'Credit limit exceeded. Please purchase more credits to continue using the AI assistant.',
        public readonly float $available = 0.0,
        public readonly float $required = 0.0
    ) {
        $response = new HTTPResponse($message, 402);
        parent::__construct($response, 402);
    }
}
