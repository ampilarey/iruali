<?php

namespace App\Business\Support;

use RuntimeException;

/** A Business tools record was saved, or a shop asked for, with no shop set (BusinessContext). */
class MissingShop extends RuntimeException {}
