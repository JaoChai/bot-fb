<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * The LINE send result is UNKNOWN (timeout / connection failure): the message
 * may or may not have been delivered, so the caller must NOT retry (duplicate
 * risk) and the owner alert must say "unknown — check the chat before
 * replying again".
 *
 * LineReplyAlertService::reasonFor() maps this to REASON_UNKNOWN so the alert
 * carries a controlled reason instead of raw exception text.
 */
class LineDeliveryUnknownException extends RuntimeException {}
