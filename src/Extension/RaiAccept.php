<?php
/**
 * @package    Plg_Pcp_RaiAccept
 * @author     Generated for Phoca Cart
 * @license    GNU General Public License version 3 or later
 */

namespace YourVendor\Plugin\Pcp\RaiAccept\Extension;

use Exception;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\CMS\Uri\Uri;
use Joomla\Database\DatabaseAwareInterface;
use Joomla\Database\DatabaseAwareTrait;
use Joomla\Registry\Registry;
use YourVendor\Plugin\Pcp\RaiAccept\Helper\ShopHelper;
use YourVendor\Plugin\Pcp\RaiAccept\Helper\ApiHelper;

\defined('_JEXEC') or die;

/**
 * RaiAccept Payment Plugin for Phoca Cart.
 *
 * Flow:
 * 1. onPCPbeforeProceedToPayment  - validacija pre plaćanja
 * 2. onPCPbeforeEmptyCartAfterOrder - ne prazni korpu odmah
 * 3. onPCPbeforeSetPaymentForm    - kreira RaiAccept order+sesiju, redirect
 * 4. onPCPafterRecievePayment     - kupac se vratio sa payment forme (success/fail/cancel)
 * 5. onPCPonPaymentWebhook        - RaiAccept šalje webhook notifikaciju
 *
 * @since  1.0.0
 */
final class RaiAccept extends CMSPlugin implements DatabaseAwareInterface
{
    use DatabaseAwareTrait;

    /**
     * Registruje event listenere za Joomla 6 PSR-14 dispatcher.
     *
     * @since 1.0.0
     */
    public function __construct($subject, array $config = [])
    {
        parent::__construct($subject, $config);

        // Eksplicitno registrujemo onPCPgetPaymentBranchInfoAdminList
        if ($subject instanceof \Joomla\Event\DispatcherInterface) {
            $subject->addListener(
                'onPCPgetPaymentBranchInfoAdminList',
                [$this, 'onPCPgetPaymentBranchInfoAdminList']
            );
        }
    }

    /**
     * @var bool
     * @since 1.0.0
     */
    protected $autoloadLanguage = true;

    /**
     * @var string
     * @since 1.0.0
     */
    protected string $name = 'raiaccept';

    // -------------------------------------------------------------------------
    // Phoca Cart Event Handlers
    // -------------------------------------------------------------------------

    /**
     * Validacija pre prelaska na plaćanje.
     *
     * @since 1.0.0
     */
    public function onPCPbeforeProceedToPayment(&$proceed, &$message, $eventData): bool
    {
        if (!$this->isMyPlugin($eventData)) {
            return true;
        }

        $proceed = 1;

        $errors = $this->initCheck();

        if (!empty($errors)) {
            $this->getApplication()->enqueueMessage(implode('<br>', $errors), 'error');
            $proceed = 0;
        }

        return true;
    }

    /**
     * Ne prazniti korpu odmah - čekamo potvrdu plaćanja.
     *
     * @since 1.0.0
     */
    public function onPCPbeforeEmptyCartAfterOrder(
        string &$proceed,
        array &$pluginData,
        Registry $componentParams,
        ?Registry $paymentParams,
        object $order,
        array $eventData = []
    ): bool {
        if (!$this->isMyPlugin($eventData)) {
            return false;
        }

        $pluginData['emptycart'] = false;

        return true;
    }

    /**
     * Kreira RaiAccept order i sesiju, redirect kupca na payment formu.
     *
     * @since 1.0.0
     */
    public function onPCPbeforeSetPaymentForm(
        string &$form,
        Registry $paramsC,
        Registry $params,
        array $order,
        array $eventData = []
    ): bool {
        if (!$this->isMyPlugin($eventData)) {
            return false;
        }

        $orderId   = (int) $order['common']->id;
        $paymentId = (isset($order['common']->payment_id) && (int) $order['common']->payment_id > 0)
            ? (int) $order['common']->payment_id
            : 0;

        // Sprečavamo dvostruku naplatu
        if ($this->isOrderCharged($orderId)) {
            ShopHelper::redirectToCart(Text::_('PLG_PCP_RAIACCEPT_ORDER_PROCESSED_ALREADY'), 'info');
            return true;
        }

        $amount   = ShopHelper::getOrderAmount($orderId);
        $orderNr  = \PhocacartOrder::getOrderNumber($orderId);
        $apiHelper = new ApiHelper($this->getCredentials($paymentId));

        try {
            // Korak 1: Autentifikacija
            $token = $apiHelper->authenticate();

            // Korak 2: Kreiranje ordera
            $orderPayload   = $this->buildOrderPayload($order, $orderId, $amount, $orderNr, $amount['rate']);
            $orderResult    = $apiHelper->createOrder($token, $orderPayload);
            $orderIdRai     = $orderResult['orderIdentification'];

            // Korak 3: Kreiranje payment sesije
            $sessionResult  = $apiHelper->createSession($token, $orderIdRai, $orderPayload);
            $redirectUrl    = $sessionResult['paymentRedirectURL'];

            // Postavljamo srpski jezik na RaiAccept payment formi
            $redirectUrl .= (str_contains($redirectUrl, '?') ? '&' : '?') . 'preferredLocale=sr';

            // Čuvamo RaiAccept order ID u bazi
            ShopHelper::saveInternalData($orderId, [
                'rai_order_id' => $orderIdRai,
            ], $this->name);


            // Redirect kupca na RaiAccept payment formu
            $this->getApplication()->redirect($redirectUrl);

        } catch (Exception $e) {
            ShopHelper::addLog(2, 'Payment - RaiAccept - ERROR', $orderId, $e->getMessage());
            ShopHelper::redirectToCart($e->getMessage());
        }

        return true;
    }

    /**
     * Kupac se vratio sa payment forme (success / fail / cancel URL).
     *
     * Browser povratak NIJE dokaz placanja: sve se provjerava kod RaiAccept API-ja.
     *
     * @since 1.0.0
     */
    public function onPCPafterRecievePayment(int $mid, array &$message, array $eventData): void
    {
        if (!$this->isMyPlugin($eventData)) {
            return;
        }

        $input          = $this->getApplication()->getInput();
        $redirectStatus = (string) $input->get('redirect_status', '');
        $orderId        = (int) $input->get('orderId', 0);
        $orderToken     = (string) $input->get('ot', '', 'string');

        if ($redirectStatus === 'cancel' || $redirectStatus === 'failed') {
            if ($orderId > 0) {
                $this->handleReturnFailure($orderId, $redirectStatus, $orderToken);
            }

            $this->getApplication()->redirect(
                Uri::root()
                . 'index.php?option=com_phocacart&view=response&task=response.paymentcancel&type=raiaccept&tmpl=component'
            );
            return;
        }

        // SUCCESS: korpu praznimo tek kad RaiAccept API potvrdi da je order placen.
        // Status ordera postavlja iskljucivo webhook (izbjegavamo dupli email).
        if ($orderId > 0 && $this->isPaidAtRaiAccept($orderId)) {
            ShopHelper::emptyCart();
        }
    }

    /**
     * Webhook notifikacija od RaiAccept.
     *
     * @since 1.0.0
     */
    public function onPCPonPaymentWebhook(int $pid, array $eventData): void
    {
        $isPost = $this->isPostRequest();

        // Fallback: ako pluginname nije postavljen (stari URL bez &type=),
        // provjeravamo da li je RaiAccept payload po strukturi
        if (!$this->isMyPlugin($eventData)) {
            if (!$isPost) {
                return;
            }

            http_response_code(200);

            $rawInput = @file_get_contents('php://input');
            $rawInput = ($rawInput !== false) ? $rawInput : '';
            $testData = json_decode($rawInput, true);

            // Ako payload ima RaiAccept strukturu (transaction + order), obradjujemo ga
            // (processWebhook sve provjerava kod RaiAccept API-ja)
            if (!empty($testData['transaction']['transactionId']) && !empty($testData['order']['orderIdentification'])) {
                $this->processWebhook($pid, $rawInput);
            }
            return;
        }

        // RaiAccept webhook je uvijek POST
        if (!$isPost) {
            http_response_code(405);
            return;
        }

        http_response_code(200);

        // emptyCart u try/catch - webhook nema korisnicku sesiju pa moze baciti exception
        try { ShopHelper::emptyCart(); } catch (\Throwable $e) {}

        $payload = @file_get_contents('php://input');
        $payload = ($payload !== false) ? $payload : '';

        if (empty($payload)) {
            ShopHelper::addLog(2, 'Payment - RaiAccept - ERROR webhook', 0, 'Empty payload');
            return;
        }

        $this->processWebhook($pid, $payload);
    }

    /**
     * Webhook handler - alternativni event koji Phoca Cart okida za notifikacije.
     *
     * @since 1.0.0
     */
    public function onPCPbeforeCheckPayment(int $pid, array $eventData): void
    {
        if (!$this->isMyPlugin($eventData)) {
            return;
        }

        if (!$this->isPostRequest()) {
            http_response_code(405);
            return;
        }

        http_response_code(200);

        try { ShopHelper::emptyCart(); } catch (\Throwable $e) {}

        $payload = @file_get_contents('php://input');

        if (empty($payload)) {
            ShopHelper::addLog(2, 'Payment - RaiAccept - ERROR check payment', 0, 'Empty payload');
            return;
        }

        $this->processWebhook($pid, $payload);
    }

    // -------------------------------------------------------------------------
    // Private methods
    // -------------------------------------------------------------------------

    /**
     * Statusi RaiAccept ordera koji znace da je order placen (barem jednom).
     */
    private const PAID_STATES = ['PAID', 'PARTIALLY_REFUNDED', 'FULLY_REFUNDED'];

    /**
     * Da li je trenutni request HTTP POST.
     *
     * @since 1.3.0
     */
    private function isPostRequest(): bool
    {
        return strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) === 'POST';
    }

    /**
     * Ucitava order iz baze i vraca kontekst SAMO ako je to RaiAccept order
     * (params_payment.method = raiaccept) koji ima sacuvan rai_order_id.
     *
     * @since 1.3.0
     */
    private function loadOrderContext(int $orderId): ?array
    {
        if ($orderId < 1) {
            return null;
        }

        try {
            $db  = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
            $row = $db->setQuery(
                $db->getQuery(true)
                   ->select('*')
                   ->from('#__phocacart_orders')
                   ->where('id = ' . $orderId)
            )->loadObject();
        } catch (\Throwable $e) {
            return null;
        }

        if (!$row) {
            return null;
        }

        $pd = !empty($row->params_payment) ? json_decode($row->params_payment, true) : [];

        if (!is_array($pd) || ($pd['method'] ?? '') !== $this->name) {
            return null;
        }

        $rai        = (array) ($pd[$this->name] ?? []);
        $raiOrderId = (string) ($rai['rai_order_id'] ?? '');

        if ($raiOrderId === '') {
            return null;
        }

        return [
            'pid'        => (int) ($row->payment_id ?? 0),
            'statusId'   => (int) ($row->status_id ?? 0),
            'orderToken' => (string) ($row->order_token ?? ''),
            'raiOrderId' => $raiOrderId,
            'rai'        => $rai,
        ];
    }

    /**
     * Trenutni status_id ordera iz baze.
     *
     * @since 1.3.0
     */
    private function getOrderStatusId(int $orderId): int
    {
        $db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);

        return (int) $db->setQuery(
            $db->getQuery(true)
               ->select('status_id')
               ->from('#__phocacart_orders')
               ->where('id = ' . $orderId)
        )->loadResult();
    }

    /**
     * Provjerava kod RaiAccept API-ja da li je order placen.
     *
     * @since 1.3.0
     */
    private function isPaidAtRaiAccept(int $orderId): bool
    {
        $ctx = $this->loadOrderContext($orderId);

        if ($ctx === null) {
            return false;
        }

        try {
            $apiHelper = new ApiHelper($this->getCredentials($ctx['pid']));
            $token     = $apiHelper->authenticate();
            $info      = $apiHelper->getOrderStatus($token, $ctx['raiOrderId']);
        } catch (\Throwable $e) {
            ShopHelper::addLog(2, 'Payment - RaiAccept - ERROR return verify', $orderId, $e->getMessage());
            return false;
        }

        return in_array((string) ($info['status'] ?? ''), self::PAID_STATES, true);
    }

    /**
     * Povratak sa cancel/fail URL-a. Status se mijenja samo ako:
     *  - order token iz URL-a odgovara orderu (URL nije moguce pogoditi),
     *  - order nije vec placen/refundiran,
     *  - RaiAccept API ne potvrdjuje da je order placen.
     *
     * @since 1.3.0
     */
    private function handleReturnFailure(int $orderId, string $redirectStatus, string $orderToken): void
    {
        $ctx = $this->loadOrderContext($orderId);

        if ($ctx === null
            || $ctx['orderToken'] === ''
            || $orderToken === ''
            || !hash_equals($ctx['orderToken'], $orderToken)
        ) {
            return;
        }

        $statuses = $this->getOrderStatuses($ctx['pid']);
        $targetId = $redirectStatus === 'cancel' ? $statuses['canceled'] : $statuses['failed'];

        $protected = [$statuses['completed'], $statuses['refunded'], $statuses['part_refunded']];

        if (in_array($ctx['statusId'], $protected, true) || $ctx['statusId'] === $targetId) {
            return;
        }

        try {
            $apiHelper = new ApiHelper($this->getCredentials($ctx['pid']));
            $token     = $apiHelper->authenticate();
            $info      = $apiHelper->getOrderStatus($token, $ctx['raiOrderId']);
        } catch (\Throwable $e) {
            ShopHelper::addLog(2, 'Payment - RaiAccept - ERROR return verify', $orderId, $e->getMessage());
            return;
        }

        if (in_array((string) ($info['status'] ?? ''), self::PAID_STATES, true)) {
            return;
        }

        ShopHelper::setOrderStatus($orderId, $targetId, strtoupper($redirectStatus));
    }

    /**
     * Belezi refund (idempotentno). Vraca false ako je taj refund vec obradjen
     * (dupli webhook ili refund izdat iz admina), true ako je upisan sada.
     *
     * @since 1.3.0
     */
    private function recordRefund(int $orderId, string $refundTxId, float $amount): bool
    {
        $pd      = ShopHelper::getPaymentData($orderId);
        $raiData = (array) ($pd[$this->name] ?? []);
        $ids     = (array) ($raiData['rai_refund_ids'] ?? []);

        if ($refundTxId !== '') {
            if (in_array($refundTxId, $ids, true)) {
                return false;
            }
            $ids[] = $refundTxId;
        }

        ShopHelper::saveInternalData($orderId, [
            'rai_refund_ids'      => $ids,
            'rai_refunded_amount' => round((float) ($raiData['rai_refunded_amount'] ?? 0) + $amount, 2),
            'rai_refund_trans_id' => $refundTxId,
        ], $this->name);

        return true;
    }

    /**
     * Poredi iznos i valutu transakcije (iz RaiAccept API-ja) sa ukupnim iznosom ordera.
     *
     * @since 1.3.0
     */
    private function amountMatchesOrder(int $orderId, array $tx): bool
    {
        try {
            $expected = ShopHelper::getOrderAmount($orderId);
        } catch (\Throwable $e) {
            ShopHelper::addLog(2, 'Payment - RaiAccept - ERROR webhook amount', $orderId, $e->getMessage());
            return false;
        }

        $expectedTotal    = round((float) $expected['total'], 2);
        $expectedCurrency = strtoupper((string) $expected['currency']);
        $txAmount         = round((float) ($tx['transactionAmount'] ?? 0), 2);
        $txCurrency       = strtoupper((string) ($tx['transactionCurrency'] ?? ''));

        if (abs($expectedTotal - $txAmount) > 0.01 || $expectedCurrency !== $txCurrency) {
            ShopHelper::addLog(2, 'Payment - RaiAccept - ERROR webhook amount mismatch', $orderId,
                'Order: ' . $expectedTotal . ' ' . $expectedCurrency . ' / RaiAccept: ' . $txAmount . ' ' . $txCurrency);
            return false;
        }

        return true;
    }

    /**
     * Procesira webhook payload od RaiAccept.
     *
     * Payload se NE koristi kao izvor istine: order, transakcija, iznos i valuta
     * provjeravaju se kod RaiAccept API-ja prije bilo kakve promjene stanja.
     *
     * @since 1.0.0
     */
    private function processWebhook(int $pid, string $payload): void
    {
        $data = json_decode($payload, true);

        if (json_last_error() !== JSON_ERROR_NONE || !is_array($data)) {
            ShopHelper::addLog(2, 'Payment - RaiAccept - ERROR webhook', 0, 'Invalid JSON payload');
            return;
        }

        $merchantOrderRef = (string) ($data['order']['invoice']['merchantOrderReference'] ?? '');
        $payloadRaiOrder  = (string) ($data['order']['orderIdentification'] ?? '');
        $transactionId    = (string) ($data['transaction']['transactionId'] ?? '');

        if ($merchantOrderRef === '' || $transactionId === '') {
            ShopHelper::addLog(2, 'Payment - RaiAccept - ERROR webhook', 0,
                'merchantOrderReference or transactionId missing');
            return;
        }

        // Pronalazimo order ID direktnim DB upitom
        // (PhocacartOrder::getOrderIdByOrderNumber nije dostupan u webhook kontekstu)
        try {
            $db      = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
            $orderId = (int) $db->setQuery(
                $db->getQuery(true)
                   ->select('id')
                   ->from('#__phocacart_orders')
                   ->where('order_number = ' . $db->quote($merchantOrderRef))
            )->loadResult();
        } catch (\Throwable $e) {
            ShopHelper::addLog(2, 'Payment - RaiAccept - ERROR webhook', 0, 'DB error: ' . $e->getMessage());
            return;
        }

        if (!$orderId) {
            ShopHelper::addLog(2, 'Payment - RaiAccept - ERROR webhook', 0,
                'Order not found for ref: ' . $merchantOrderRef);
            return;
        }

        // Mora biti RaiAccept order sa sacuvanim rai_order_id koji odgovara payload-u
        $ctx = $this->loadOrderContext($orderId);

        if ($ctx === null) {
            ShopHelper::addLog(2, 'Payment - RaiAccept - ERROR webhook', $orderId,
                'Order is not a RaiAccept order or has no RaiAccept order id');
            return;
        }

        if ($payloadRaiOrder === '' || !hash_equals($ctx['raiOrderId'], $payloadRaiOrder)) {
            ShopHelper::addLog(2, 'Payment - RaiAccept - ERROR webhook', $orderId,
                'RaiAccept order id mismatch');
            return;
        }

        // Kredencijali i statusi uvijek od payment metode samog ordera (ne iz URL parametra pid)
        $pid = $ctx['pid'];

        try {
            $statuses = $this->getOrderStatuses($pid);
        } catch (\Throwable $e) {
            ShopHelper::addLog(2, 'Payment - RaiAccept - ERROR getOrderStatuses', $orderId, $e->getMessage() . ' ' . $e->getFile() . ':' . $e->getLine());
            // Koristimo default statuse
            $statuses = ['completed' => 6, 'failed' => 7, 'canceled' => 3, 'refunded' => 5, 'part_refunded' => 5];
        }

        // Verifikacija kod RaiAccept API-ja. Ako ne uspije, ne mijenjamo nista.
        try {
            $apiHelper    = new ApiHelper($this->getCredentials($pid));
            $token        = $apiHelper->authenticate();
            $orderInfo    = $apiHelper->getOrderStatus($token, $ctx['raiOrderId']);
            $transactions = $apiHelper->getTransactions($token, $ctx['raiOrderId']);
        } catch (\Throwable $e) {
            ShopHelper::addLog(2, 'Payment - RaiAccept - ERROR webhook verify', $orderId, $e->getMessage());
            return;
        }

        $verifiedTx = null;
        $purchaseTx = null;

        foreach ((array) $transactions as $tx) {
            $tx = (array) $tx;

            if ((string) ($tx['transactionId'] ?? '') === $transactionId) {
                $verifiedTx = $tx;
            }

            if ($purchaseTx === null
                && ($tx['transactionType'] ?? '') === 'PURCHASE'
                && ($tx['status'] ?? '') === 'SUCCESS'
            ) {
                $purchaseTx = $tx;
            }
        }

        if ($verifiedTx === null) {
            ShopHelper::addLog(2, 'Payment - RaiAccept - ERROR webhook', $orderId,
                'Transaction not found at RaiAccept: ' . $transactionId);
            return;
        }

        $orderApiStatus = (string) ($orderInfo['status'] ?? '');

        // Tip i status transakcije dolaze od RaiAccept API-ja, ne iz payload-a
        switch ((string) ($verifiedTx['transactionType'] ?? '')) {
            case 'REFUND':
                $this->handleVerifiedRefund($orderId, $ctx, $verifiedTx, $purchaseTx, $orderApiStatus, $statuses);
                return;

            case 'PURCHASE':
                $this->handleVerifiedPurchase($orderId, $verifiedTx, $orderApiStatus, $statuses);
                return;

            default:
                ShopHelper::addLog(1, 'Payment - RaiAccept - webhook ignored', $orderId,
                    'Unsupported transaction type');
        }
    }

    /**
     * Obrada verifikovane PURCHASE transakcije.
     *
     * @since 1.3.0
     */
    private function handleVerifiedPurchase(int $orderId, array $tx, string $orderApiStatus, array $statuses): void
    {
        if (($tx['status'] ?? '') === 'SUCCESS') {
            // Iznos i valuta moraju odgovarati ordera prije nego sto bilo sta upisemo
            if (!$this->amountMatchesOrder($orderId, $tx)) {
                return;
            }

            ShopHelper::saveInternalData($orderId, [
                'rai_transaction_id' => (string) $tx['transactionId'],
                'rai_status_code'    => (string) ($tx['statusCode'] ?? ''),
            ], $this->name);

            // Status postavljamo samo dok je RaiAccept order PAID i dok order nije vec Completed
            // (webhook stize vise puta; kasni PURCHASE webhook nakon refunda ne smije prepisati status)
            if ($orderApiStatus !== 'PAID') {
                return;
            }

            if ($this->getOrderStatusId($orderId) !== $statuses['completed']) {
                ShopHelper::setOrderStatus($orderId, $statuses['completed'], 'COMPLETED');
            }

            ShopHelper::addLog(1, 'Payment - RaiAccept - SUCCESS', $orderId,
                'Payment completed. Transaction: ' . $tx['transactionId']);
            return;
        }

        // Neuspjelo placanje - mapiramo na osnovu statusa RaiAccept ordera
        switch ($orderApiStatus) {
            case 'FAILED':
                $targetId = $statuses['failed'];
                $label    = 'FAILED';
                break;

            case 'CANCELED':
            case 'ABANDONED':
                $targetId = $statuses['canceled'];
                $label    = 'CANCELED';
                break;

            default:
                return;
        }

        $current   = $this->getOrderStatusId($orderId);
        $protected = [$statuses['completed'], $statuses['refunded'], $statuses['part_refunded']];

        if (in_array($current, $protected, true) || $current === $targetId) {
            return;
        }

        ShopHelper::setOrderStatus($orderId, $targetId, $label);
        ShopHelper::addLog(1, 'Payment - RaiAccept - ' . $label, $orderId,
            'Payment ' . strtolower($label) . '. Status code: ' . ($tx['statusCode'] ?? ''));
    }

    /**
     * Obrada verifikovane REFUND transakcije (idempotentno).
     *
     * @since 1.3.0
     */
    private function handleVerifiedRefund(
        int $orderId,
        array $ctx,
        array $tx,
        ?array $purchaseTx,
        string $orderApiStatus,
        array $statuses
    ): void {
        $refundTxId = (string) $tx['transactionId'];

        if (($tx['status'] ?? '') !== 'SUCCESS') {
            ShopHelper::addLog(1, 'Payment - RaiAccept - REFUND FAILED', $orderId,
                'Refund transaction status: ' . ($tx['status'] ?? ''));
            return;
        }

        // Stari orderi bez sacuvanog rai_transaction_id: uzimamo ga iz RaiAccept transakcija
        if (empty($ctx['rai']['rai_transaction_id']) && $purchaseTx !== null) {
            ShopHelper::saveInternalData($orderId, [
                'rai_transaction_id' => (string) $purchaseTx['transactionId'],
            ], $this->name);
        }

        // Iznos refunda je iz RaiAccept API-ja. Ako je ovaj refund vec obradjen
        // (dupli webhook ili refund izdat iz admina), ne radimo nista.
        if (!$this->recordRefund($orderId, $refundTxId, (float) ($tx['transactionAmount'] ?? 0))) {
            return;
        }

        $this->processRefundWebhook($orderId, 'SUCCESS', $orderApiStatus, $statuses, $refundTxId);
    }

    /**
     * Procesira refund webhook.
     *
     * @since 1.0.0
     */
    private function processRefundWebhook(
        int $orderId,
        string $transactionStatus,
        string $orderStatus,
        array $statuses,
        ?string $transactionId
    ): void {


        if ($transactionStatus !== 'SUCCESS') {
            ShopHelper::addLog(1, 'Payment - RaiAccept - REFUND FAILED', $orderId,
                'Refund transaction status: ' . $transactionStatus);
            return;
        }

        // Biramo status na osnovu toga da li je parcijalni ili potpuni refund
        $pcpStatusId = match($orderStatus) {
            'PARTIALLY_REFUNDED' => $statuses['part_refunded'],
            'FULLY_REFUNDED'     => $statuses['refunded'],
            default              => $statuses['refunded'], // ako ne znamo, stavljamo refunded
        };

        $statusLabel = $orderStatus === 'PARTIALLY_REFUNDED' ? 'PARTIALLY REFUNDED' : 'REFUNDED';

        ShopHelper::setOrderStatus($orderId, $pcpStatusId, $statusLabel);
        ShopHelper::addLog(1, 'Payment - RaiAccept - REFUNDED', $orderId,
            $statusLabel . '. Transaction: ' . $transactionId);
    }

    /**
     * Gradi payload za RaiAccept order API.
     *
     * @since 1.0.0
     */
    private function buildOrderPayload(array $order, int $orderId, array $amount, string $orderNr, float $rate = 1.0): array
    {
        $baseUrl = Uri::root();

        $paymentId  = (int) ($order['common']->payment_id ?? 0);
        $successUrl = $baseUrl . 'index.php?option=com_phocacart&view=response&task=response.paymentrecieve&type=raiaccept&tmpl=component&orderId=' . $orderId . '&pid=' . $paymentId . '&redirect_status=success';
        // Order token na fail/cancel URL-u: sprjecava da neko tudji URL promijeni status ordera
        $orderToken = (string) ($order['common']->order_token ?? '');
        $tokenParam = $orderToken !== '' ? '&ot=' . urlencode($orderToken) : '';
        $failUrl    = $baseUrl . 'index.php?option=com_phocacart&view=response&task=response.paymentrecieve&type=raiaccept&tmpl=component&orderId=' . $orderId . '&pid=' . $paymentId . '&redirect_status=failed' . $tokenParam;
        $cancelUrl  = $baseUrl . 'index.php?option=com_phocacart&view=response&task=response.paymentrecieve&type=raiaccept&tmpl=component&orderId=' . $orderId . '&pid=' . $paymentId . '&redirect_status=cancel' . $tokenParam;
        $webhookUrl = $baseUrl . 'index.php?option=com_phocacart&view=response&task=response.paymentwebhook&type=raiaccept&pid=' . $paymentId;

        // Debug: logujemo $order strukturu da vidimo tačna polja

        $b = $order['bas']['b'] ?? [];
        $s = $order['bas']['s'] ?? $b;

        // Phoca Cart Form Fields koristi name_first / name_last
        // address_1, phone_1 itd. - sa fallback na stare kljuceve
        $billingFirst   = trim($b['name_first'] ?? $b['firstname'] ?? '');
        $billingLast    = trim($b['name_last']  ?? $b['lastname']  ?? '');
        $billingStreet  = trim(($b['address_1'] ?? $b['address'] ?? '') . ' ' . ($b['address_2'] ?? $b['address2'] ?? ''));
        $billingCity    = trim($b['city']    ?? '');
        $billingZip     = trim($b['zip']     ?? $b['postal_code'] ?? '');
        $billingCountry = $this->getCountryIso3(trim($b['country_code_2'] ?? $b['country_code'] ?? ''));
        $email          = trim($b['email']   ?? '');
        $phone          = trim($b['phone_1'] ?? $b['phone'] ?? '');

        // Ako shipping nema ime (guest bez posebne shipping adrese), kopiramo iz billing-a
        $shippingFirst   = trim($s['name_first'] ?? $s['firstname'] ?? '') ?: $billingFirst;
        $shippingLast    = trim($s['name_last']  ?? $s['lastname']  ?? '') ?: $billingLast;
        $shippingStreet  = trim(($s['address_1'] ?? $s['address'] ?? '') . ' ' . ($s['address_2'] ?? $s['address2'] ?? '')) ?: $billingStreet;
        $shippingCity    = trim($s['city']    ?? '') ?: $billingCity;
        $shippingZip     = trim($s['zip']     ?? $s['postal_code'] ?? '') ?: $billingZip;
        $shippingCountry = $this->getCountryIso3(trim($s['country_code_2'] ?? $s['country_code'] ?? '')) ?: $billingCountry;

        // Formatiranje telefona - RaiAccept prihvata +381 ili 00381 format, bez razmaka
        if (!empty($phone) && !str_starts_with($phone, '+') && !str_starts_with($phone, '00')) {
            $phone = '+381' . ltrim($phone, '0');
        }

        // Stavke ordera
        $items = [];
        if (!empty($order['products'])) {
            foreach ($order['products'] as $product) {
                // Phoca Cart: brutto/dbrutto su u default valuti shopa
                // Mnozimo sa exchange rate da dobijemo cenu u valuti transakcije
                $dbrutto = (float) ($product->dbrutto ?? 0);
                $brutto  = (float) ($product->brutto  ?? 0);
                $price   = round(($dbrutto > 0 ? $dbrutto : $brutto) * $rate, 2);
                $qty   = (int) ($product->quantity ?? $product->qty ?? 1);
                $title = (string) ($product->title ?? $product->name ?? 'Product');

                $items[] = [
                    'description'   => $title,
                    'numberOfItems' => $qty,
                    'price'         => $price,
                ];
            }
        }

        if (empty($items)) {
            $items[] = [
                'description'   => 'Order ' . $orderNr,
                'numberOfItems' => 1,
                'price'         => (float) $amount['total'],
            ];
        }

        // Gradimo consumer - samo neprazna polja
        $consumer = ['firstName' => $billingFirst, 'lastName' => $billingLast];
        if (!empty($email)) {
            $consumer['email'] = $email;
        }
        if (!empty($phone)) {
            $consumer['mobilePhone'] = $phone;
        }
        $ip = $_SERVER['REMOTE_ADDR'] ?? '';
        if (!empty($ip)) {
            $consumer['ipAddress'] = $ip;
        }

        // Gradimo billing adresu - samo neprazna polja
        $billing = [];
        if (!empty($billingFirst))   { $billing['firstName']      = $billingFirst; }
        if (!empty($billingLast))    { $billing['lastName']       = $billingLast; }
        if (!empty($billingStreet))  { $billing['addressStreet1'] = $billingStreet; }
        if (!empty($billingCity))    { $billing['city']           = $billingCity; }
        if (!empty($billingZip))     { $billing['postalCode']     = $billingZip; }
        if (!empty($billingCountry)) { $billing['country']        = $billingCountry; }

        // Gradimo shipping adresu - samo neprazna polja
        $shipping = [];
        if (!empty($shippingFirst))   { $shipping['firstName']      = $shippingFirst; }
        if (!empty($shippingLast))    { $shipping['lastName']       = $shippingLast; }
        if (!empty($shippingStreet))  { $shipping['addressStreet1'] = $shippingStreet; }
        if (!empty($shippingCity))    { $shipping['city']           = $shippingCity; }
        if (!empty($shippingZip))     { $shipping['postalCode']     = $shippingZip; }
        if (!empty($shippingCountry)) { $shipping['country']        = $shippingCountry; }

        $payload = [
            'consumer'                => $consumer,
            'invoice' => [
                'amount'                 => (float) $amount['total'],
                'currency'               => strtoupper($amount['currency']),
                'description'            => 'Phoca Cart order: ' . $orderNr,
                'merchantOrderReference' => (string) $orderNr,
                'items'                  => $items,
            ],
            'paymentMethodPreference' => 'CARD',
            'urls' => [
                'successUrl'      => $successUrl,
                'failUrl'         => $failUrl,
                'cancelUrl'       => $cancelUrl,
                'notificationUrl' => $webhookUrl,
            ],
        ];

        if (!empty($billing))  { $payload['billingAddress']  = $billing; }
        if (!empty($shipping)) { $payload['shippingAddress'] = $shipping; }

        // One-click checkout: samo za ulogovane korisnike (ne guest)
        $userId = (int) ($order['common']->user_id ?? 0);
        if ($userId > 0) {
            $payload['recurring'] = [
                'customerReference' => 'joomla-user-' . $userId,
                'recurringModel'    => 'ONE_CLICK_CHECKOUT',
            ];
        }

        return $payload;
    }

    /**
     * Konvertuje ISO2 kod zemlje u ISO3 (RaiAccept zahteva ISO 3166-1 alpha-3).
     *
     * @since 1.0.0
     */
    private function getCountryIso3(string $iso2): string
    {
        $map = [
            'RS' => 'SRB', 'DE' => 'DEU', 'AT' => 'AUT', 'CH' => 'CHE',
            'HR' => 'HRV', 'BA' => 'BIH', 'SI' => 'SVN', 'SK' => 'SVK',
            'HU' => 'HUN', 'RO' => 'ROU', 'BG' => 'BGR', 'MK' => 'MKD',
            'ME' => 'MNE', 'AL' => 'ALB', 'XK' => 'XKX', 'PL' => 'POL',
            'CZ' => 'CZE', 'FR' => 'FRA', 'IT' => 'ITA', 'ES' => 'ESP',
            'PT' => 'PRT', 'NL' => 'NLD', 'BE' => 'BEL', 'SE' => 'SWE',
            'NO' => 'NOR', 'DK' => 'DNK', 'FI' => 'FIN', 'GB' => 'GBR',
            'US' => 'USA', 'CA' => 'CAN', 'AU' => 'AUS', 'TR' => 'TUR',
            'GR' => 'GRC', 'CY' => 'CYP', 'LU' => 'LUX', 'IE' => 'IRL',
            'UA' => 'UKR', 'RU' => 'RUS',
        ];

        return $map[strtoupper($iso2)] ?? strtoupper($iso2);
    }

    /**
     * Proverava da li je order već naplaćen.
     *
     * @since 1.0.0
     */
    private function isOrderCharged(int $orderId): bool
    {
        $paymentData = ShopHelper::getPaymentData($orderId);
        $internalData = $paymentData[$this->name] ?? null;

        return !empty($internalData['rai_transaction_id']);
    }

    /**
     * Dohvata credentials direktno iz baze.
     * Koristi se u Ajax kontekstu gdje PhocacartPayment klasa nije dostupna.
     *
     * @since 1.0.0
     */
    private function getCredentialsFromDb(int $pid): array
    {
        // Phoca Cart čuva payment method params u #__phocacart_payment_methods
        // a ne u #__extensions
        $db     = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
        $params = $db->setQuery(
            $db->getQuery(true)
               ->select('params')
               ->from('#__phocacart_payment_methods')
               ->where('id = ' . (int) $pid)
        )->loadResult();

        if (empty($params)) {
            throw new \RuntimeException('RaiAccept payment method params not found for pid=' . $pid);
        }

        $registry = new Registry($params);

        return [
            'sandbox'  => (bool) $registry->get('sandbox', 1),
            'username' => trim($registry->get('api_username', '')),
            'password' => trim($registry->get('api_password', '')),
        ];
    }

    /**
     * Dohvata credentials iz plugin parametara.
     *
     * @since 1.0.0
     */
    private function getCredentials(int $pid): array
    {
        $params  = ShopHelper::getPaymentMethod($pid)->params;
        $sandbox = (bool) $params->get('sandbox', 0);

        return [
            'sandbox'  => $sandbox,
            'username' => trim($params->get('api_username', '')),
            'password' => trim($params->get('api_password', '')),
        ];
    }

    /**
     * Dohvata statuse ordera iz plugin parametara.
     *
     * @since 1.0.0
     */
    private function getOrderStatuses(int $pid): array
    {
        // Pokušavamo kroz ShopHelper (checkout kontekst gdje je Phoca Cart učitan)
        // Ako ne uspije, čitamo direktno iz $this->params
        try {
            $params = ShopHelper::getPaymentMethod($pid)->params;
        } catch (\Throwable $e) {
            $params = $this->params;
        }

        return [
            'completed'     => (int) $params->get('status_completed', 6),
            'failed'        => (int) $params->get('status_failed', 7),
            'canceled'      => (int) $params->get('status_canceled', 3),
            'refunded'      => (int) $params->get('status_refunded', 5),
            'part_refunded' => (int) $params->get('status_part_refunded', 5),
        ];
    }

    /**
     * Proverava minimalne uslove za rad plugina.
     *
     * @since 1.0.0
     */
    private function initCheck(): array
    {
        return [];
    }


    /**
     * Prikazuje RaiAccept refund panel u admin listi orderova.
     *
     * @since 1.0.0
     */
    public function onPCPgetPaymentBranchInfoAdminList(\Joomla\Event\Event $event): void
    {
        $pid         = $event->getArgument('context');
        $item        = $event->getArgument('order');
        $paymentInfo = $event->getArgument('paymentMethod');
        $eventData   = $event->getArgument('eventData', []);

        if (!$this->isMyPlugin($eventData)) {
            return;
        }

        $paymentData = !empty($item->params_payment)
            ? json_decode($item->params_payment, true)
            : [];

        $raiData    = $paymentData['raiaccept'] ?? [];
        $raiTransId = $raiData['rai_transaction_id'] ?? '';
        $raiOrderId = $raiData['rai_order_id']       ?? '';

        if (empty($raiOrderId)) {
            return;
        }

        $currency        = preg_replace('/[^A-Z]/', '', strtoupper((string) ($item->currency_code ?? 'RSD')));
        $rate            = (float) ($item->currency_exchange_rate ?? 1);
        $totalAmountRaw  = (float) ($item->total_amount_currency ?? 0);
        $totalAmount     = $totalAmountRaw > 0 ? $totalAmountRaw : round((float)($item->total_amount ?? 0) * $rate, 2);
        $alreadyRefunded = (float) ($raiData['rai_refunded_amount'] ?? 0);
        $availableAmount = round($totalAmount - $alreadyRefunded, 2);

        if ($availableAmount <= 0) {
            $event->setArgument('result', [['content' => '<div class="badge text-bg-success mt-1">Fully Refunded</div>']]);
            return;
        }

        if (empty($raiTransId)) {
            $event->setArgument('result', [['content' => '<div class="badge text-bg-warning mt-1">Transaction ID missing</div>']]);
            return;
        }

        $orderId   = (int) $item->id;
        $paymentId = (int) ($item->payment_id ?? 0);
        $ajaxUrl   = Uri::root() . 'administrator/index.php?option=com_ajax&plugin=raiaccept&group=pcp&format=json&task=refund';
        $csrfToken = \Joomla\CMS\Session\Session::getFormToken();

        $content = '<div class="mt-1" id="rai-panel-' . $orderId . '">'
            . '<div class="input-group input-group-sm">'
            . '<input type="number" class="form-control form-control-sm" id="rai-amount-' . $orderId . '"'
            . ' value="' . $availableAmount . '" min="0.01" max="' . $availableAmount . '" step="0.01" style="max-width:90px">'
            . '<span class="input-group-text">' . htmlspecialchars($currency) . '</span>'
            . '<button type="button" class="btn btn-warning btn-sm" onclick="raiRefund_' . $orderId . '(event)">'
            . '&#8617; Refund</button>'
            . '</div>'
            . '<div id="rai-msg-' . $orderId . '" class="small mt-1"></div>'
            . '</div>'
            . '<script>'
            . 'function raiRefund_' . $orderId . '(e){'
            . 'e.preventDefault();e.stopPropagation();'
            . 'var a=parseFloat(document.getElementById("rai-amount-' . $orderId . '").value);'
            . 'if(isNaN(a)||a<=0||a>' . $availableAmount . '+0.001){'
            . 'document.getElementById("rai-msg-' . $orderId . '").innerHTML="<span class=\'text-danger\'>Invalid amount</span>";return false;}'
            . 'if(!window.confirm("Refund "+a.toFixed(2)+" ' . $currency . ' for order #' . $orderId . '?"))return false;'
            . 'var btn=e.target;btn.disabled=true;btn.innerHTML="...";'
            . 'window.fetch("' . $ajaxUrl . '",{'
            . 'method:"POST",'
            . 'headers:{"Content-Type":"application/json","X-Requested-With":"XMLHttpRequest"},'
            . 'body:JSON.stringify({'
            . 'orderId:' . $orderId . ','
            . 'amount:a,'
            . '"' . $csrfToken . '":1'
            . '})})'
            . '.then(function(r){return r.json();})'
            . '.then(function(d){'
            . 'btn.disabled=false;btn.innerHTML="&#8617; Refund";'
            . 'var msg=document.getElementById("rai-msg-' . $orderId . '");'
            // com_ajax omata odgovor u {success,message,data}; top-level success je true cak i kad je refund odbijen
            . 'var r=d;if(d&&d.data!==undefined&&d.data!==null){r=d.data;}if(Array.isArray(r)){r=r[0];}r=r||{};'
            . 'if(d&&d.success===false&&!r.message){r={success:false,message:d.message};}'
            . 'if(r.success===true){msg.innerHTML="<span class=\'text-success\'>"+r.message+"</span>";'
            . 'setTimeout(function(){window.location.reload();},1200);}'
            . 'else{msg.innerHTML="<span class=\'text-danger\'>"+(r.message||"Error")+"</span>";}'
            . '})'
            . '.catch(function(){'
            . 'btn.disabled=false;btn.innerHTML="&#8617; Refund";'
            . 'document.getElementById("rai-msg-' . $orderId . '").innerHTML="<span class=\'text-danger\'>Network error</span>";'
            . '});return false;}'
            . '</script>';

        $event->setArgument('result', [['content' => $content]]);
    }

    /**
     * Ajax handler za refund iz admin liste orderova.
     * URL: administrator/index.php?option=com_ajax&plugin=raiaccept&group=pcp&format=json&task=refund
     *
     * @since 1.0.0
     */
    public function onAjaxRaiaccept(): array
    {
        // Učitavamo Phoca Cart bootstrap jer nije dostupan u Ajax kontekstu
        $bootstrapPath = JPATH_ADMINISTRATOR . '/components/com_phocacart/libraries/bootstrap.php';
        if (file_exists($bootstrapPath)) {
            require_once $bootstrapPath;
        }

        $app  = $this->getApplication();
        $user = $app->getIdentity();

        if (!$user->authorise('core.edit', 'com_phocacart')) {
            return ['success' => false, 'message' => 'Unauthorized'];
        }

        $rawBody    = @file_get_contents('php://input');
        $body       = json_decode($rawBody ?: '', true) ?? [];
        $csrfToken  = \Joomla\CMS\Session\Session::getFormToken();

        if (empty($body[$csrfToken])) {
            return ['success' => false, 'message' => 'Invalid token'];
        }

        // Iz request body-a uzimamo samo orderId i iznos.
        // Sve ostalo (RaiAccept order/transakcija, payment metoda, valuta) dolazi iz baze.
        $orderId = (int)   ($body['orderId'] ?? 0);
        $amount  = (float) ($body['amount']  ?? 0);

        if ($orderId < 1 || $amount <= 0) {
            return ['success' => false, 'message' => 'Invalid parameters'];
        }

        $ctx = $this->loadOrderContext($orderId);

        if ($ctx === null) {
            return ['success' => false, 'message' => 'Not a RaiAccept order'];
        }

        $raiOrderId = $ctx['raiOrderId'];
        $raiTransId = (string) ($ctx['rai']['rai_transaction_id'] ?? '');
        $paymentId  = $ctx['pid'];

        if ($raiTransId === '') {
            return ['success' => false, 'message' => 'Transaction ID missing'];
        }

        try {
            // Ukupan iznos i valuta ordera (isti izvor koji je poslat RaiAccept-u pri checkoutu)
            $expected    = ShopHelper::getOrderAmount($orderId);
            $totalAmount = round((float) $expected['total'], 2);
            $currency    = strtoupper((string) $expected['currency']);

            // Sprjecava refund veci od iznosa ordera umanjenog za vec refundirano
            $alreadyRefunded = (float) ($ctx['rai']['rai_refunded_amount'] ?? 0);
            $maxRefundable   = round($totalAmount - $alreadyRefunded, 2);

            if ($amount > $maxRefundable + 0.01) {
                return ['success' => false, 'message' => 'Refund amount exceeds available amount (' . $maxRefundable . ' ' . $currency . ')'];
            }

            $apiHelper = new ApiHelper($this->getCredentialsFromDb($paymentId));
            $authToken = $apiHelper->authenticate();

            $result     = $apiHelper->refund($authToken, $raiOrderId, $raiTransId, $amount, $currency);
            $refundTxId = (string) ($result['transactionId'] ?? '');

            // Idempotentno: ako je webhook za ovaj refund vec stigao i obradio ga,
            // recordRefund vraca false i status ne diramo ponovo (nema duplog emaila).
            $isNew = $this->recordRefund($orderId, $refundTxId, $amount);

            if ($isNew) {
                $pd          = ShopHelper::getPaymentData($orderId);
                $newRefunded = round((float) (($pd[$this->name]['rai_refunded_amount'] ?? 0)), 2);

                $statuses    = $this->getOrderStatuses($paymentId);
                $isPartial   = $newRefunded < $totalAmount - 0.01;
                $statusId    = $isPartial ? $statuses['part_refunded'] : $statuses['refunded'];
                $statusLabel = $isPartial ? 'PARTIALLY REFUNDED' : 'REFUNDED';

                ShopHelper::setOrderStatus($orderId, $statusId, $statusLabel);

                \PhocacartLog::add(1, 'Payment - RaiAccept - REFUND', $orderId,
                    'Admin refund: ' . $amount . ' ' . $currency . ' | TX: ' . $refundTxId);
            }

            return [
                'success' => true,
                'message' => 'Refund of ' . number_format($amount, 2) . ' ' . $currency . ' successful.',
            ];

        } catch (\Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }


    /**
     * Provera da li je event za ovaj plugin.
     *
     * @since 1.0.0
     */
    private function isMyPlugin(array $eventData): bool
    {
        // Koristimo != umesto !== zbog mogucih type razlika (string vs string)
        // Isti pristup kao PayPal plugin
        if (!isset($eventData['pluginname']) || $eventData['pluginname'] != $this->name) {
            return false;
        }
        return true;
    }
}
