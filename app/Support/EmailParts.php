<?php

namespace App\Support;

use App\Models\Order;
use Illuminate\Support\HtmlString;

/**
 * Pieces for notification emails beyond plain lines, after Bake & Grill's email partials: a sign-in code in a
 * framed box, an order's items and totals as a table, and label/value rows in a soft panel. Each is one line of
 * HTML with inline styles (an HtmlString is not escaped by the template, and HTML on one line at the start of
 * a line passes through the Markdown step untouched). Passed to MailMessage::line().
 */
class EmailParts
{
    private const INK = '#0F2A3A';

    private const MUTED = '#4A6270';

    private const BRAND = '#0B7A70';

    private const LINE = '#DCE6E3';

    /** The code large, as one string (it copies without spaces), in a dashed frame. */
    public static function code(string $code, string $label): HtmlString
    {
        return new HtmlString(
            '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin: 4px 0 14px;"><tr>'
            .'<td align="center" style="background-color: #EEF6F4; border: 2px dashed '.self::BRAND.'; border-radius: 14px; padding: 18px 12px 16px; text-align: center;">'
            .'<p style="margin: 0 0 4px; font-size: 12px; line-height: 16px; font-weight: 700; letter-spacing: 1.5px; text-transform: uppercase; color: '.self::MUTED.'; text-align: center;">'.e($label).'</p>'
            .'<p style="margin: 0; font-family: \'SF Mono\', Menlo, Consolas, \'Courier New\', monospace; font-size: 38px; line-height: 46px; font-weight: 700; letter-spacing: 10px; color: '.self::INK.'; text-align: center;" dir="ltr">'.e($code).'</p>'
            .'</td></tr></table>'
        );
    }

    /**
     * Label / value rows in a soft panel.
     *
     * @param  list<array{0: string, 1: string}>  $rows
     */
    public static function rows(array $rows): HtmlString
    {
        $html = '';
        foreach (array_values($rows) as $i => [$label, $value]) {
            $edge = $i > 0 ? ' border-top: 1px solid '.self::LINE.';' : '';
            $html .= '<tr><td style="padding: 8px 0; font-size: 13px; line-height: 18px; color: '.self::MUTED.';'.$edge.'">'.e($label).'</td>'
                .'<td align="right" style="padding: 8px 0 8px 12px; font-size: 14px; line-height: 18px; font-weight: 700; color: '.self::INK.'; text-align: right;'.$edge.'">'.e($value).'</td></tr>';
        }

        return new HtmlString('<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color: #F7FAF9; border: 1px solid '.self::LINE.'; border-radius: 12px; margin: 4px 0 14px;"><tr><td style="padding: 4px 16px;"><table role="presentation" width="100%" cellpadding="0" cellspacing="0">'.$html.'</table></td></tr></table>');
    }

    /** An order's items, discounts, delivery and total, as on a receipt. */
    public static function orderSummary(Order $order): HtmlString
    {
        $order->loadMissing('items.product');
        $cell = 'padding: 9px 0; border-bottom: 1px solid #EEF2F1; font-size: 14px; line-height: 20px; color: '.self::INK.';';
        $html = '';
        foreach ($order->items as $item) {
            $html .= '<tr><td valign="top" style="'.$cell.'"><strong>'.(int) $item->quantity.' ×</strong> '.e($item->displayName()).'</td>'
                .'<td valign="top" align="right" style="'.$cell.' padding-left: 12px; font-weight: 700; white-space: nowrap; text-align: right;" dir="ltr">'.e(Money::format($item->price * $item->quantity)).'</td></tr>';
        }
        $line = fn (string $label, string $amount, string $colour = self::INK) => '<tr><td style="padding: 4px 0; font-size: 14px; line-height: 20px; color: '.self::MUTED.';">'.e($label).'</td>'
            .'<td align="right" style="padding: 4px 0; font-size: 14px; line-height: 20px; color: '.$colour.'; text-align: right; white-space: nowrap;" dir="ltr">'.e($amount).'</td></tr>';
        $totals = '';
        if ((float) $order->shop_discount > 0) {
            $totals .= $line(__('Shop discounts (multi-buy offers and shop codes)'), '− '.Money::format((float) $order->shop_discount), '#15803D');
        }
        if ((float) $order->voucher_discount > 0) {
            $totals .= $line(__('Voucher'), '− '.Money::format((float) $order->voucher_discount), '#15803D');
        }
        if ((float) $order->points_redeemed_discount > 0) {
            $totals .= $line(__('Loyalty points'), '− '.Money::format((float) $order->points_redeemed_discount), '#15803D');
        }
        $totals .= $line(__('Delivery'), Money::format((float) $order->shipping_amount));
        $totals .= '<tr><td style="padding: 10px 0 0; border-top: 2px solid '.self::INK.'; font-size: 17px; line-height: 22px; font-weight: 700; color: '.self::INK.';">'.e(__('Total')).'</td>'
            .'<td align="right" style="padding: 10px 0 0; border-top: 2px solid '.self::INK.'; font-size: 17px; line-height: 22px; font-weight: 700; color: '.self::BRAND.'; text-align: right; white-space: nowrap;" dir="ltr">'.e(Money::format((float) $order->total_amount)).'</td></tr>';

        return new HtmlString('<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin: 4px 0 6px;">'.$html.'</table>'
            .'<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin: 0 0 14px;">'.$totals.'</table>');
    }
}
