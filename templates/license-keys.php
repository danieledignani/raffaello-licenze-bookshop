<?php
/**
 * Al posto dei template delle chiavi di License Manager negli ordini con licenze RSCU
 * (vedi Customer::template()). $action_args arriva da wc_get_template().
 */

if (!defined('ABSPATH')) {
    exit;
}

\RaffaelloLicenzeBookshop\Customer::license_keys($action_args['template_name'], $action_args['args']);
