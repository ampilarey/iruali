<?php

namespace App\Business\Support;

use RuntimeException;

/** A Business tools record of one shop was about to be changed while another shop is set (OfShop). */
class ShopMismatch extends RuntimeException {}
