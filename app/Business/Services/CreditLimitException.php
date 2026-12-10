<?php

namespace App\Business\Services;

/** An invoice would take a customer over their credit limit: it needs the owner's or a manager's yes. */
class CreditLimitException extends BooksException {}
