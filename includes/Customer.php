<?php

namespace RaffaelloLicenzeBookshop;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Licenze RSCU viste dal cliente, al posto dei template di License Manager che lo
 * mandano a Raffaello Player:
 *
 * - nell'ordine (pagina di conferma e "Il mio account") i codici e, se per un prodotto ce n'è uno
 *   solo, il pulsante che lo attiva sul suo account di Raffaello Scuola. Più copie dello stesso
 *   prodotto sono per più insegnanti: solo i codici da distribuire;
 * - nelle email i codici con il link all'ordine.
 *
 * Il pulsante chiama Raffaello Scuola subito (evento licenze_attivate, idempotente).
 */
class Customer
{
    /** Più l'id della licenza: quando il cliente l'ha attivata sul suo account. */
    const META_ATTIVATA = '_rscu_attivata_';

    const CAMPO = 'rlb_attiva';

    /** Pagina «I miei contenuti» di Raffaello Scuola, passando dal login. */
    const INGRESSO = '/?raffaello_licenze=1';

    const TEMPLATE = [
        'myaccount/lmfwc-license-keys.php',
        'emails/lmfwc-email-order-license-keys.php',
        'emails/plain/lmfwc-email-order-license-keys.php',
    ];

    public static function register(): void
    {
        add_action('woocommerce_order_details_after_order_table', [self::class, 'order_details'], 5);
        add_filter('wc_get_template', [self::class, 'template'], 10, 3);
        add_action('template_redirect', [self::class, 'submit']);
    }

    /** Licenze RSCU dell'ordine, per prodotto: ['nome' => ..., 'chiavi' => [id licenza => chiave]]. */
    private static function prodotti(\WC_Order $order): array
    {
        // La condizione di License Manager per mostrarle: il suo filtro va in errore se un prodotto dell'ordine è stato eliminato.
        if (!Plugin::dependencies_ok() || ($order->get_status() !== 'completed' && !$order->get_meta('lmfwc_order_complete'))) {
            return [];
        }
        $out = [];
        foreach (self::split(apply_filters('lmfwc_get_customer_license_keys', $order))[0] as $product_id => $row) {
            $out[$product_id]['nome'] = $row['name'];
            foreach ($row['keys'] as $license) {
                $out[$product_id]['chiavi'][(int) $license->getId()] = $license->getDecryptedLicenseKey();
            }
        }
        return $out;
    }

    /* ----------------------------------------------------------------------
     * Template di License Manager
     * -------------------------------------------------------------------- */

    public static function template($template, $name, $args)
    {
        return in_array($name, self::TEMPLATE, true) && self::split($args['data'])[0]
            ? RLB_PLUGIN_DIR . 'templates/license-keys.php'
            : $template;
    }

    /** I dati di License Manager (prodotto → nome e chiavi) divisi in [RSCU, altre]. */
    private static function split(array $data): array
    {
        $out = [[], []];
        foreach ($data as $product_id => $row) {
            foreach ($row['keys'] as $license) {
                $i = strpos($license->getDecryptedLicenseKey(), Sender::PREFISSO) === 0 ? 0 : 1;
                $out[$i][$product_id]['name'] = $row['name'];
                $out[$i][$product_id]['keys'][] = $license;
            }
        }
        return $out;
    }

    /** Il template di License Manager con le sole altre chiavi, poi, nelle email, le RSCU: nell'ordine sono nel riquadro. */
    public static function license_keys(string $name, array $args): void
    {
        list($rscu, $altre) = self::split($args['data']);
        if ($altre) {
            wc_get_template($name, ['data' => $altre] + $args, '', LMFWC_TEMPLATES_DIR);
        }
        // Non per un ordine revocato, né nelle email di rimborso, che partono prima della revoca.
        if (strpos($name, 'emails/') === 0 && !$args['order']->get_meta(Sender::META_REVOCATO) && strpos($args['email']->id, 'refunded') === false) {
            self::email($rscu, $args['order'], strpos($name, 'emails/plain/') === 0);
        }
    }

    private static function email(array $prodotti, \WC_Order $order, bool $plain): void
    {
        $url = Config::current()['ok'] && get_user_meta($order->get_customer_id(), 'ri_oidc_sub', true) ? $order->get_view_order_url() : '';
        if ($plain) {
            echo "\n" . __('Raffaello Scuola', 'raffaello-licenze-bookshop') . "\n\n";
        } else {
            echo '<h2>' . esc_html__('Raffaello Scuola', 'raffaello-licenze-bookshop') . '</h2>';
        }
        foreach ($prodotti as $p) {
            $chiavi = array_map(function ($license) {
                return $license->getDecryptedLicenseKey();
            }, $p['keys']);
            // Può essere già attivata: l'email di ordine completato parte dopo quella di ordine in lavorazione.
            $attivata = count($chiavi) === 1 && $order->get_meta(self::META_ATTIVATA . $p['keys'][0]->getId());
            $attiva = $url !== '' && count($chiavi) === 1 && !$attivata;
            if ($attivata) {
                $testo = __('Hai già attivato questa licenza sul tuo account di Raffaello Scuola.', 'raffaello-licenze-bookshop');
            } elseif ($attiva) {
                $testo = __('Per usarla sul tuo account apri l\'ordine e premi «Attiva sul mio account».', 'raffaello-licenze-bookshop');
            } else {
                $testo = self::istruzioni(count($chiavi));
            }
            if ($plain) {
                // Testo semplice: un esc_html() lascerebbe le entità nel messaggio.
                echo wp_strip_all_tags($p['name']) . "\n" . implode("\n", $chiavi) . "\n" . $testo . "\n" . ($attiva ? esc_url_raw($url) . "\n" : '') . "\n";
                continue;
            }
            echo '<table class="td" cellspacing="0" cellpadding="6" border="1" style="width:100%;margin-bottom:12px"><tbody><tr><th class="td" style="text-align:left">' . esc_html($p['name']) . '</th></tr>';
            foreach ($chiavi as $chiave) {
                echo '<tr><td class="td" style="text-align:left"><code>' . esc_html($chiave) . '</code></td></tr>';
            }
            echo '</tbody></table><p style="margin-bottom:40px">' . esc_html($testo);
            if ($attiva) {
                echo ' <a href="' . esc_url($url) . '">' . esc_html__('Apri l\'ordine', 'raffaello-licenze-bookshop') . '</a>';
            }
            echo '</p>';
        }
    }

    private static function istruzioni(int $copie): string
    {
        return $copie > 1
            ? __('Dai un codice a ogni insegnante: lo inserisce su Raffaello Scuola, nella pagina «I miei contenuti». Ogni codice vale per un solo account.', 'raffaello-licenze-bookshop')
            : __('Inserisci il codice su Raffaello Scuola, nella pagina «I miei contenuti».', 'raffaello-licenze-bookshop');
    }

    /* ----------------------------------------------------------------------
     * Ordine: codici e pulsante
     * -------------------------------------------------------------------- */

    public static function order_details($order): void
    {
        $order = wc_get_order($order);
        $prodotti = self::prodotti($order);
        if (!$prodotti) {
            return;
        }
        echo '<section id="rlb-scuola"><h2>' . esc_html__('Raffaello Scuola', 'raffaello-licenze-bookshop') . '</h2>';
        if ($order->get_meta(Sender::META_REVOCATO)) {
            echo '<p>' . esc_html__('La licenza non è più attiva: l\'ordine è stato rimborsato o annullato.', 'raffaello-licenze-bookshop') . '</p></section>';
            return;
        }
        foreach ($prodotti as $p) {
            echo '<table class="shop_table"><thead><tr><th>' . esc_html($p['nome']) . '</th></tr></thead><tbody>';
            foreach ($p['chiavi'] as $id => $chiave) {
                echo '<tr><td><span class="lmfwc-myaccount-license-key">' . esc_html($chiave) . '</span></td></tr>';
            }
            echo '</tbody></table>';
            if (self::can_activate($order, $p['chiavi'])) {
                self::button($order, $id);
            } else {
                echo '<p>' . esc_html(self::istruzioni(count($p['chiavi']))) . '</p>';
            }
        }
        echo '</section>';
    }

    /**
     * Il cliente collegato può attivare sul suo account il codice di un prodotto: l'ordine è suo e non
     * revocato, il codice è uno solo ed è quello fotografato, che va a Scuola, ha un account Raffaello
     * Identity e Scuola è collegata.
     */
    private static function can_activate(\WC_Order $order, array $chiavi): bool
    {
        return count($chiavi) === 1
            && ($order->get_meta(Sender::META_LICENZE)[key($chiavi)]['chiave'] ?? null) === reset($chiavi)
            && get_current_user_id() && get_current_user_id() === $order->get_customer_id()
            && !$order->get_meta(Sender::META_REVOCATO)
            && get_user_meta(get_current_user_id(), 'ri_oidc_sub', true)
            && Config::current()['ok'];
    }

    private static function button(\WC_Order $order, int $id): void
    {
        if ($order->get_meta(self::META_ATTIVATA . $id)) {
            echo '<p>' . esc_html__('Hai attivato questa licenza sul tuo account. Se su Raffaello Scuola non la trovi, inserisci lì il codice.', 'raffaello-licenze-bookshop') . '</p>'
                . '<p><a class="button" href="' . esc_url(Config::current()['url'] . self::INGRESSO) . '">' . esc_html__('Apri su Raffaello Scuola', 'raffaello-licenze-bookshop') . '</a></p>';
            return;
        }
        echo '<form method="post" action="' . esc_url($order->get_view_order_url()) . '">';
        wp_nonce_field(self::CAMPO . $id, '_wpnonce', false);
        echo '<input type="hidden" name="rlb_ordine" value="' . esc_attr($order->get_id()) . '">';
        echo '<button type="submit" class="button" name="' . esc_attr(self::CAMPO) . '" value="' . esc_attr($id) . '">' . esc_html__('Attiva sul mio account', 'raffaello-licenze-bookshop') . '</button>';
        echo '<p>' . esc_html__('È per un collega? Dagli il codice: lo inserisce su Raffaello Scuola, nella pagina «I miei contenuti».', 'raffaello-licenze-bookshop') . '</p></form>';
    }

    /* ----------------------------------------------------------------------
     * Invio del pulsante
     * -------------------------------------------------------------------- */

    /** Pulsante premuto: attiva la licenza su Scuola e torna all'ordine con l'esito. */
    public static function submit(): void
    {
        if (!isset($_POST[self::CAMPO], $_POST['rlb_ordine'])) {
            return;
        }
        $id = absint($_POST[self::CAMPO]);
        $order = wc_get_order(absint($_POST['rlb_ordine']));
        $chiavi = [];
        if ($order instanceof \WC_Order && wp_verify_nonce(sanitize_key($_POST['_wpnonce'] ?? ''), self::CAMPO . $id)) {
            foreach (self::prodotti($order) as $p) {
                if (isset($p['chiavi'][$id])) {
                    $chiavi = $p['chiavi'];
                }
            }
        }
        if (!$chiavi || !self::can_activate($order, $chiavi)) {
            wc_add_notice(__('Attivazione non riuscita: ricarica la pagina dell\'ordine e riprova.', 'raffaello-licenze-bookshop'), 'error');
            wp_safe_redirect(wc_get_account_endpoint_url('orders'));
            exit;
        }

        // Un secondo clic, o un'altra scheda, trova la licenza già attivata.
        if (!$order->get_meta(self::META_ATTIVATA . $id)) {
            $esito = Sender::attiva($order, $id, (string) get_user_meta(get_current_user_id(), 'ri_oidc_sub', true));
            if ($esito === 'attivata') {
                $order->update_meta_data(self::META_ATTIVATA . $id, time());
                $order->save();
                $order->add_order_note(sprintf('Raffaello Scuola: il cliente ha attivato la licenza %s sul suo account.', Log::mask($chiavi[$id])));
                wc_add_notice(__('Licenza attivata sul tuo account di Raffaello Scuola.', 'raffaello-licenze-bookshop'));
            } else {
                wc_add_notice(self::messaggio($esito), 'error');
            }
        }
        wp_safe_redirect($order->get_view_order_url() . '#rlb-scuola');
        exit;
    }

    private static function messaggio(string $esito): string
    {
        switch ($esito) {
            case 'gia_utilizzata':
                return __('Questo codice è già stato attivato da un altro account.', 'raffaello-licenze-bookshop');
            case 'revocata':
            case 'non_attiva':
            case 'conflitto':
            case 'formato':
                return __('Questa licenza non si può attivare. Per informazioni contatta l\'assistenza.', 'raffaello-licenze-bookshop');
            case 'in_attesa_configurazione':
                return __('Il contenuto sarà disponibile a breve su Raffaello Scuola: riprova più tardi.', 'raffaello-licenze-bookshop');
            default:
                return __('Raffaello Scuola non risponde: riprova fra qualche minuto. Il codice resta valido.', 'raffaello-licenze-bookshop');
        }
    }
}
