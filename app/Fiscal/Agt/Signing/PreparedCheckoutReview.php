<?php

namespace App\Fiscal\Agt\Signing;

use RuntimeException;

/** Roll back the temporary draft and all of its children before handing the review to the device. */
final class PreparedCheckoutReview extends RuntimeException
{
    /** @param array<string,mixed> $review */
    public function __construct(#[\SensitiveParameter] public readonly array $review)
    {
        parent::__construct('Checkout ready for review.');
    }
}
