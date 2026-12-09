<?php

namespace SilverStripe\Omnipay\Service;

use Omnipay\Common\AbstractGateway;
use Omnipay\Common\CreditCard;
use Omnipay\Common\Exception\OmnipayException;
use Omnipay\Common\GatewayFactory;
use Omnipay\Common\Helper;
use Omnipay\Common\Message\AbstractRequest;
use Omnipay\Common\Message\AbstractResponse;
use Omnipay\Common\Message\NotificationInterface;
use Omnipay\Common\Message\RequestInterface;
use Omnipay\Common\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use SilverStripe\Control\Controller;
use SilverStripe\Control\Director;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Extensible;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Omnipay\Exception\InvalidConfigurationException;
use SilverStripe\Omnipay\Exception\InvalidStateException;
use SilverStripe\Omnipay\GatewayInfo;
use SilverStripe\Omnipay\Stripe\StripeGatewayFieldsProvider;
use SilverStripe\Omnipay\Helper\ErrorHandling;
use SilverStripe\Omnipay\Helper\Logging;
use SilverStripe\Omnipay\Model\Message\PaymentMessage;
use SilverStripe\Omnipay\Model\Payment;
use SilverStripe\Omnipay\PaymentGatewayController;

/**
 * Provides wrapper methods for interacting with the omnipay gateways library.
 *
 * Interfaces with the omnipay library.
 * @property LoggerInterface $logger
 * @property LoggerInterface $exceptionLogger
 */
abstract class PaymentService
{
    use Configurable;
    use Extensible;
    use Injectable;

    public const MESSAGE_NOTIFICATION_ERROR = 'NotificationError';

    public const MESSAGE_NOTIFICATION_SUCCESSFUL = 'NotificationSuccessful';

    public const MESSAGE_NOTIFICATION_PENDING = 'NotificationPending';

    /** @var list<string> */
    public const NOTIFICATION_ERROR_MESSAGE_TYPES = [
        self::MESSAGE_NOTIFICATION_ERROR,
    ];

    /**
     * When true, keys in the data passed to a service that match a gateway parameter (eg. `username`,
     * `password`, `signature`, `testMode` or anything set in the gateway `parameters` config) are removed
     * before the data is sent to the gateway. This prevents (user supplied) data, such as a form submission
     * containing a "Password" field, from overriding gateway credentials and settings.
     *
     * Set to false to allow gateway parameters to be overridden from service data. Extensions can still
     * modify gateway data via the `onBefore…` hooks, which run after this filtering.
     *
     * @config
     */
    private static bool $protect_gateway_parameters = true;

    /**
     * Payment states from which {@see cancel()} may void a payment.
     * @config
     * @var list<string>
     */
    private static array $cancellable_states = [
        'Created',
        'PendingPurchase',
        'PendingAuthorization',
        'PendingCreateCard',
    ];

    /**
     * Whether SuccessUrl / FailureUrl may point to another host. When false, off-site
     * URLs are replaced with the site base URL to prevent open redirects.
     * @config
     */
    private static bool $allow_external_return_urls = false;

    /**
     * @var array<string, string>
     */
    private static $dependencies = [
        'logger' => '%$SilverStripe\Omnipay\Logger',
        'exceptionLogger' => '%$SilverStripe\Omnipay\ExceptionLogger',
    ];

    /**
     * @var LoggerInterface
     */
    protected $logger;

    /**
     * @var LoggerInterface
     */
    protected $exceptionLogger;

    /**
     * @var Payment
     */
    protected $payment;

    /**
     * @var AbstractResponse|ResponseInterface|null
     */
    protected $response;

    /**
     * @var GatewayFactory|null
     */
    protected $gatewayFactory;

    /**
     * @param Payment $payment the payment instance
     */
    public function __construct(Payment $payment)
    {
        $this->payment = $payment;
    }

    /**
     * Initiate a gateway request with some user/application supplied data.
     * @param array<string, mixed> $data payment data
     * @throws InvalidStateException when the payment is in a state that prevents running `complete`
     * @throws InvalidConfigurationException when there's a misconfiguration in the module itself
     * @return ServiceResponse the service response
     */
    abstract public function initiate(array $data = []): ServiceResponse;

    /**
     * Complete a previously initiated gateway request.
     * This is separate from initiate, since some requests require more than one step. Eg. offsite payments or
     * payments to gateways that return asynchronous responses.
     * @param array<string, mixed> $data payment data
     * @param bool $isNotification whether or not this was called from a notification callback (async). Defaults to false
     * @throws InvalidStateException when the payment is in a state that prevents running `complete`
     * @throws InvalidConfigurationException when there's a misconfiguration in the module itself
     * @return ServiceResponse the service response
     */
    abstract public function complete(array $data = [], bool $isNotification = false): ServiceResponse;

    /**
     * Cancel a payment
     *
     * @throws \Exception
     * @throws \SilverStripe\Core\Validation\ValidationException
     * @throws \SilverStripe\Omnipay\Exception\ServiceException
     * @return ServiceResponse
     */
    public function cancel(): ServiceResponse
    {
        // Only payments awaiting the customer at an offsite gateway can be cancelled. Other states (eg. Authorized,
        // PendingCapture, PendingRefund) have gateway-side state that a local void wouldn't reverse.
        if (!in_array($this->payment->Status, static::config()->get('cancellable_states'), true)) {
            return $this->generateServiceResponse(
                ServiceResponse::SERVICE_CANCELLED | ServiceResponse::SERVICE_ERROR
            );
        }

        $this->payment->Status = 'Void';
        $this->payment->write();
        ErrorHandling::safeExtend($this->payment, 'onCancelled');

        return $this->generateServiceResponse(ServiceResponse::SERVICE_CANCELLED);
    }

    /**
     * Get the payment associated with this service.
     *
     * @return Payment
     */
    public function getPayment(): Payment
    {
        return $this->payment;
    }

    /**
     * Get the omnipay gateway associated with this payment,
     * with configuration applied.
     *
     * @throws \RuntimeException when gateway doesn't exist or isn't an {@see AbstractGateway}.
     */
    public function oGateway(): AbstractGateway
    {
        $gatewayName = $this->payment->Gateway;

        $gateway = $this->getGatewayFactory()->create(GatewayInfo::getGatewayClass($gatewayName));

        if (!$gateway instanceof AbstractGateway) {
            throw new \RuntimeException(sprintf('Gateway "%s" must extend AbstractGateway', $gatewayName));
        }

        $parameters = GatewayInfo::getParameters($gatewayName);

        if (is_array($parameters)) {
            $gateway->initialize($parameters);
        }

        return $gateway;
    }

    /**
     * True when the payment uses {@link \Omnipay\Stripe\PaymentIntentsGateway}.
     */
    protected function isStripePaymentIntentsGateway(): bool
    {
        return StripeGatewayFieldsProvider::isPaymentIntentsGateway($this->payment->Gateway);
    }

    /**
     * Remember the PaymentIntent of a Stripe Payment Intents response that redirects the customer (eg. for
     * 3-D Secure), so the PaymentIntent can be confirmed when the customer returns. Doesn't write the payment.
     */
    protected function storeStripePaymentIntentReference(mixed $response): void
    {
        if (!$this->isStripePaymentIntentsGateway() || !is_object($response)
            || !method_exists($response, 'getPaymentIntentReference')
        ) {
            return;
        }

        $reference = $response->getPaymentIntentReference();
        if (is_string($reference) && $reference !== '') {
            $this->payment->TransactionReference = $reference;
        }
    }

    /**
     * Pass the transaction reference the gateway returned when it redirected the customer (or started waiting for a
     * notification) to the completing request, for gateways that need it there (eg. Mollie's `tr_` id for
     * completePurchase). The reference is taken from this payment's own logged response, never from the incoming
     * request, and only when the caller didn't supply one. Stripe Payment Intents uses its own paymentIntentReference.
     *
     * @param array<string, mixed> $gatewayData
     * @param list<string> $messageTypes the response message types that carry the reference
     */
    protected function addStoredTransactionReference(array &$gatewayData, array $messageTypes): void
    {
        if (!empty($gatewayData['transactionReference']) || $this->isStripePaymentIntentsGateway()
            || !$this->payment->isInDB()
        ) {
            return;
        }

        $messages = $this->payment->Messages()->filter('Type', $messageTypes)->sort('ID', 'DESC');
        foreach ($messages as $message) {
            $reference = (string) $message->Reference;
            if ($reference !== '') {
                $gatewayData['transactionReference'] = $reference;
                return;
            }
        }
    }

    /**
     * Wrap the response to the request that starts a payment (purchase or authorize). With async notifications, a
     * response that waits for the gateway is pending, but a definite refusal (not successful, no redirect and not
     * pending at the gateway, eg. a rejected API request) is an error: no notification will follow it, so the shop
     * must not treat the payment as underway.
     */
    protected function wrapInitialOmnipayResponse(ResponseInterface $omnipayResponse): ServiceResponse
    {
        if (GatewayInfo::shouldUseAsyncNotifications($this->payment->Gateway)
            && !$omnipayResponse->isSuccessful()
            && !$omnipayResponse->isRedirect()
            && !(method_exists($omnipayResponse, 'isPending') && $omnipayResponse->isPending())
        ) {
            return $this->generateServiceResponse(ServiceResponse::SERVICE_ERROR, $omnipayResponse);
        }

        return $this->wrapOmnipayResponse($omnipayResponse);
    }

    /**
     * Handle a notification via gateway->acceptNotification.
     *
     * This just invokes `acceptNotification` on the gateway (if available) and wraps the return value in
     * the proper ServiceResponse.
     *
     * @throws InvalidConfigurationException
     * @throws \Omnipay\Common\Exception\InvalidRequestException
     * @throws \SilverStripe\Omnipay\Exception\ServiceException
     * @return ServiceResponse
     */
    public function handleNotification(): ServiceResponse
    {
        $gateway = $this->oGateway();
        if (!$gateway->supportsAcceptNotification()) {
            throw new InvalidConfigurationException(
                sprintf('The gateway "%s" doesn\'t support "acceptNotification"', $this->payment->Gateway)
            );
        }

        // Deal with the notification, according to the omnipay documentation
        // https://github.com/thephpleague/omnipay#incoming-notifications
        $notification = null;
        try {
            $notification = $gateway->acceptNotification();
        } catch (OmnipayException $e) {
            $this->createMessage(self::MESSAGE_NOTIFICATION_ERROR, $e);
            return $this->generateServiceResponse(
                ServiceResponse::SERVICE_NOTIFICATION | ServiceResponse::SERVICE_ERROR
            );
        }

        if (!($notification instanceof NotificationInterface)) {
            $this->createMessage(
                self::MESSAGE_NOTIFICATION_ERROR,
                'Notification from Omnipay doesn\'t implement NotificationInterface'
            );
            return $this->generateServiceResponse(
                ServiceResponse::SERVICE_NOTIFICATION | ServiceResponse::SERVICE_ERROR
            );
        }

        switch ($notification->getTransactionStatus()) {
            case NotificationInterface::STATUS_COMPLETED:
                $this->createMessage(self::MESSAGE_NOTIFICATION_SUCCESSFUL, $notification);
                return $this->generateServiceResponse(ServiceResponse::SERVICE_NOTIFICATION, $notification);
            case NotificationInterface::STATUS_PENDING:
                $this->createMessage(self::MESSAGE_NOTIFICATION_PENDING, $notification);
                return $this->generateServiceResponse(
                    ServiceResponse::SERVICE_NOTIFICATION | ServiceResponse::SERVICE_PENDING,
                    $notification
                );
        }

        // The only status left is error
        $this->createMessage(self::MESSAGE_NOTIFICATION_ERROR, $notification);
        return $this->generateServiceResponse(
            ServiceResponse::SERVICE_NOTIFICATION | ServiceResponse::SERVICE_ERROR,
            $notification
        );
    }

    /**
     * Complete a pending payment for an offsite gateway that doesn't implement the matching
     * "complete…" method (eg. `completePurchase`), see issue #186.
     *
     * Such gateways don't send any data back with the customer, so the customer returning to the site
     * is no proof of payment. Instead:
     * * An incoming notification is processed via `acceptNotification` and completes the payment.
     * * A returning customer gets a pending response if the gateway is configured to use
     *   async notifications (`use_async_notification`). The notification will complete the payment.
     *
     * @param bool $isNotification whether this is a notification from the gateway
     * @param string $endStatus the payment status to set once the payment has been completed
     * @param string $errorMessageType message type to log on errors
     * @param string $method name of the unsupported gateway method (for error messages)
     * @throws InvalidConfigurationException when the payment can't be completed with this gateway
     */
    protected function completeWithoutGatewayMethod(
        bool $isNotification,
        string $endStatus,
        string $errorMessageType,
        string $method
    ): ServiceResponse {
        $gatewayName = $this->payment->Gateway;

        if ($isNotification && $this->oGateway()->supportsAcceptNotification()) {
            $serviceResponse = $this->handleNotification();

            if ($serviceResponse->isError() || $serviceResponse->isAwaitingNotification()) {
                return $serviceResponse;
            }

            $notification = $serviceResponse->getOmnipayResponse();
            $reference = $notification ? $notification->getTransactionReference() : null;
            if ($this->payment->TransactionReference && $reference != $this->payment->TransactionReference) {
                $serviceResponse->addFlag(ServiceResponse::SERVICE_ERROR);
                $this->createMessage($errorMessageType, 'Transaction references do not match!');
                return $serviceResponse;
            }

            if ($serviceResponse->isSuccessful()) {
                $this->markCompleted($endStatus, $serviceResponse, $notification);
            }

            return $serviceResponse;
        }

        if (!$isNotification && GatewayInfo::shouldUseAsyncNotifications($gatewayName)) {
            return $this->generateServiceResponse(ServiceResponse::SERVICE_PENDING);
        }

        throw new InvalidConfigurationException(sprintf(
            'The gateway "%s" doesn\'t support %s. Enable "use_async_notification" for gateways that '
            . 'confirm payments with notifications only.',
            $gatewayName,
            $method
        ));
    }

    /**
     * Collect common data parameters to pass to the gateway.
     * This method should merge in common data that is required by all services.
     *
     * If you override this method, make sure to merge your data with parent::gatherGatewayData
     *
     * @param array<string, mixed> $data incoming data for the gateway
     * @param bool $includeCardOrToken whether or not to include card or token data
     * @return array<string, mixed>
     */
    protected function gatherGatewayData(array $data = [], bool $includeCardOrToken = true): array
    {
        if (static::config()->get('protect_gateway_parameters')) {
            $data = $this->removeGatewayParameters($data);
        }

        //set the client IP address, if not already set
        if (!isset($data['clientIp']) && ($controller = Controller::curr())) {
            $data['clientIp'] = $controller->getRequest()->getIP();
        }

        $gatewaydata = array_merge($data, [
            'amount' => (float)$this->payment->MoneyAmount,
            'currency' => $this->payment->MoneyCurrency,
            //set all gateway return/cancel/notify urls to PaymentGatewayController endpoint
            'returnUrl' => $this->getEndpointUrl("complete"),
            'cancelUrl' => $this->getEndpointUrl("cancel"),
            'notifyUrl' => $this->getEndpointUrl("notify")
        ]);

        if ($this->isStripePaymentIntentsGateway()) {
            // Confirm the PaymentIntent when it's created, otherwise its status stays requires_confirmation and
            // the gateway reports a failure without a message (see Omnipay\Stripe\Message\PaymentIntents\Response)
            if (!isset($gatewaydata['confirm'])) {
                $gatewaydata['confirm'] = true;
            }

            // completePurchase/completeAuthorize confirm the PaymentIntent that was stored when the customer was
            // redirected (see storeStripePaymentIntentReference). Never take it from the incoming data, so a
            // PaymentIntent of another payment can't be used to complete this one.
            unset($gatewaydata['paymentIntentReference']);
            $reference = (string) $this->payment->TransactionReference;
            if (str_starts_with($reference, 'pi_')) {
                $gatewaydata['paymentIntentReference'] = $reference;
            }
        }

        // Often, the shop will want to pass in a transaction ID (order #, etc), but if there's
        // not one we need to set it as Ominpay requires this.
        if (!isset($gatewaydata['transactionId'])) {
            $gatewaydata['transactionId'] = $this->payment->Identifier;
        }

        if ($includeCardOrToken) {
            // We only look for a card if we aren't already provided with a token
            // Increasingly we can expect tokens or nonce's to be more common (e.g. Stripe and Braintree)
            $tokenKey = GatewayInfo::getTokenKey($this->payment->Gateway);
            if (empty($gatewaydata[$tokenKey])) {
                $gatewaydata['card'] = $this->getCreditCard($data);
            } elseif ($tokenKey !== 'token') {
                // some gateways (eg. braintree) use a different key but we need to normalize that for omnipay.
                // Stripe Payment Intents expects the payment method ID (pm_…) as `paymentMethod`, so leave it as is.
                if (!($tokenKey === 'paymentMethod' && $this->isStripePaymentIntentsGateway())) {
                    $gatewaydata['token'] = $gatewaydata[$tokenKey];
                    unset($gatewaydata[$tokenKey]);
                }
            }
        }

        return $gatewaydata;
    }

    /**
     * Remove all entries from the given data that would override a parameter of the gateway.
     *
     * Omnipay applies request data via setters (eg. a "Password" key calls `setPassword`), with keys
     * matched case-insensitively. Gateway parameters are the gateway defaults plus configured parameters.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    protected function removeGatewayParameters(array $data): array
    {
        $normalize = fn ($key) => strtolower(Helper::camelCase((string) $key));

        $gatewayKeys = array_merge(
            array_keys($this->oGateway()->getDefaultParameters()),
            array_keys(GatewayInfo::getParameters($this->payment->Gateway) ?? [])
        );
        $protected = array_flip(array_map($normalize, $gatewayKeys));

        foreach (array_keys($data) as $key) {
            if (isset($protected[$normalize($key)])) {
                unset($data[$key]);
                $this->logger?->notice(sprintf(
                    'Removed "%s" from data for gateway "%s": it would override a gateway parameter',
                    $key,
                    $this->payment->Gateway
                ));
            }
        }

        return $data;
    }

    /**
     * Generate a return/notify url for off-site gateways (completePayment).
     * @param string $action the action to call on the endpoint (complete, notify or cancel)
     * @return string endpoint url
     */
    protected function getEndpointUrl(string $action): string
    {
        return PaymentGatewayController::getEndpointUrl($action, $this->payment->Identifier);
    }

    /**
     * Get a service response from the given Omnipay response
     * @param ResponseInterface $omnipayResponse
     * @param bool $isNotification whether or not this response is a response to a notification
     * @throws \SilverStripe\Omnipay\Exception\ServiceException
     * @return ServiceResponse
     */
    protected function wrapOmnipayResponse(ResponseInterface $omnipayResponse, bool $isNotification = false): ServiceResponse
    {
        if ($isNotification) {
            $flags = ServiceResponse::SERVICE_NOTIFICATION;
            if (!$omnipayResponse->isSuccessful()) {
                $flags |= ServiceResponse::SERVICE_ERROR;
            }
            return $this->generateServiceResponse($flags, $omnipayResponse);
        }

        $isAsync = GatewayInfo::shouldUseAsyncNotifications($this->payment->Gateway);
        $flags = $isAsync ? ServiceResponse::SERVICE_PENDING : 0;

        if (!$omnipayResponse->isSuccessful() && !$omnipayResponse->isRedirect() && !$isAsync) {
            $flags |= ServiceResponse::SERVICE_ERROR;
        }

        return $this->generateServiceResponse($flags, $omnipayResponse);
    }

    /**
     * Mark this payment process as completed.
     * This sets the desired end-status on the payment, sets the transaction reference and writes the payment.
     *
     * In subclasses, you'll want to override this and:
     * * Log/Write the payment message
     * * Call a "complete" hook
     *
     * Don't forget to call the parent method from your subclass!
     *
     * @param string $endStatus the end state to set on the payment
     * @param ServiceResponse $serviceResponse the service response
     * @param mixed $gatewayMessage the message from Omnipay
     * @throws \SilverStripe\Core\Validation\ValidationException
     */
    protected function markCompleted(string $endStatus, ServiceResponse $serviceResponse, mixed $gatewayMessage): void
    {
        $this->payment->Status = $endStatus;
        if ($gatewayMessage && ($reference = $gatewayMessage->getTransactionReference())) {
            $this->payment->TransactionReference = $reference;
        }
        $this->payment->write();
    }

    /**
     * Create a partial payment that will be based on the current payment.
     * This new payment will inherit the Gateway, TransactionReference, SuccessUrl and FailureUrl
     * of the initial payment.
     * @param float|string $amount the amount that the partial payment should have
     * @param string $status the desired payment status
     * @param boolean $write whether or not to directly write the new Payment to DB (optional)
     * @throws \Exception
     * @return Payment the newly created payment (already written to the DB)
     */
    protected function createPartialPayment($amount, $status, $write = true)
    {
        /** @var Payment $payment */
        $payment = Payment::create([
            'Gateway' => $this->payment->Gateway,
            'TransactionReference' => $this->payment->TransactionReference,
            'SuccessUrl' => $this->payment->SuccessUrl,
            'FailureUrl' => $this->payment->FailureUrl,
            'InitialPaymentID' => $this->payment->ID
        ]);

        $payment->setCurrency($this->payment->getCurrency());
        $payment->setAmount((float) $amount);

        // set status later, because otherwise amount and currency become immutable
        $payment->Status = $status;

        // allow extensions to update/modify the partial payment
        ErrorHandling::safeExtend($this, 'updatePartialPayment', $payment, $this->payment);

        if ($write) {
            ErrorHandling::safeguard(function () use (&$payment) {
                $payment->write();
            }, 'Unable to write newly created partial Payment!');
        }

        return $payment;
    }

    /**
     * Generate a service response
     * @param int $flags a combination of service flags
     * @param AbstractResponse|ResponseInterface|NotificationInterface|null $omnipayData the response or notification from the Omnipay gateway
     * @throws \SilverStripe\Omnipay\Exception\ServiceException
     * @return ServiceResponse
     */
    protected function generateServiceResponse(
        int $flags,
        AbstractResponse|ResponseInterface|NotificationInterface|null $omnipayData = null
    ): ServiceResponse {
        $response = new ServiceResponse($this->payment, $flags);

        if ($omnipayData) {
            $response->setOmnipayResponse($omnipayData);
        }

        // redirects and notifications don't need a target URL.
        if (!$response->isNotification() && !$response->isRedirect()) {
            $response->setTargetUrl($this->sanitizeReturnUrl(
                ($response->isError() || $response->isCancelled())
                    ? $this->payment->FailureUrl
                    : $this->payment->SuccessUrl
            ));
        }

        // Hook to update service response via extensions. This can be used to customize the service response
        ErrorHandling::safeExtend($this, 'updateServiceResponse', $response);

        return $response;
    }

    /**
     * Ensure a success/failure URL points to this site, unless `allow_external_return_urls` is enabled.
     * Off-site URLs are replaced with the site base URL to prevent open redirects.
     */
    protected function sanitizeReturnUrl(?string $url): ?string
    {
        if (empty($url)
            || static::config()->get('allow_external_return_urls')
            || Director::is_site_url($url)
        ) {
            return $url;
        }

        $this->logger?->warning(sprintf(
            'Refusing to redirect payment %s to off-site URL "%s"; using the site base URL instead.',
            $this->payment->Identifier,
            $url
        ));

        return Director::absoluteBaseURL();
    }

    /**
     * Record a transaction on this for this payment.
     *
     * @param string $type Message type constant (see message-type constants on each payment service class).
     *
     * @param array<string, mixed>|string|AbstractResponse|AbstractRequest|RequestInterface|ResponseInterface|OmnipayException|NotificationInterface|null $data
     *
     * @throws \Omnipay\Common\Exception\InvalidRequestException
     * @return PaymentMessage newly created DataObject, saved to database.
     */
    protected function createMessage(string $type, mixed $data = null): PaymentMessage
    {
        $output = [];

        if (is_string($data)) {
            $output = [
                'Message' => mb_substr($data, 0, 254)
            ];
        } elseif (is_array($data)) {
            $output = $data;
        } elseif ($data instanceof \Exception) {
            $output = [
                'Message' => mb_substr($data->getMessage(), 0, 254),
                'Code' => (string) $data->getCode(),
                'Exception' => get_class($data),
                'Backtrace' => $data->getTraceAsString()
            ];
        } elseif ($data instanceof AbstractResponse) {
            $output = [
                'Message' => mb_substr($data->getMessage() ?? '', 0, 254),
                'Code' => $data->getCode(),
                'Reference' => $data->getTransactionReference(),
                'Data' => $data->getData()
            ];
        } elseif ($data instanceof ResponseInterface) {
            $output = [
                'Message' => mb_substr($data->getMessage() ?? '', 0, 254),
                'Code' => $data->getCode(),
                'Reference' => $data->getTransactionReference(),
                'Data' => $data->getData()
            ];
        } elseif ($data instanceof AbstractRequest) {
            $output = [
                'Token' => $data->getToken(),
                'CardReference' => $data->getCardReference(),
                'Amount' => $data->getAmount(),
                'Currency' => $data->getCurrency(),
                'Description' => $data->getDescription(),
                'TransactionId' => $data->getTransactionId(),
                'Reference' => $data->getTransactionReference(),
                'ClientIp' => $data->getClientIp(),
                'ReturnUrl' => $data->getReturnUrl(),
                'CancelUrl' => $data->getCancelUrl(),
                'NotifyUrl' => $data->getNotifyUrl(),
                'Parameters' => $data->getParameters()
            ];
        } elseif ($data instanceof RequestInterface) {
            $output = [
                'Parameters' => $data->getParameters()
            ];
        } elseif ($data instanceof NotificationInterface) {
            $output = [
                'Message' => mb_substr($data->getMessage() ?? '', 0, 254),
                'Code' => $data->getTransactionStatus(),
                'Reference' => $data->getTransactionReference(),
                'Data' => $data->getData()
            ];
        }
        $output = array_merge($output, [
            'PaymentID' => $this->payment->ID,
            'Gateway' => $this->payment->Gateway,
            'Type' => $type,
        ]);

        if (PaymentMessage::isRequestMessageType($type)) {
            if (isset($output['ReturnUrl'])) {
                $output['SuccessURL'] = $output['ReturnUrl'];
                unset($output['ReturnUrl']);
            }
            if (isset($output['CancelUrl'])) {
                $output['FailureURL'] = $output['CancelUrl'];
                unset($output['CancelUrl']);
            }
        }

        if ($data instanceof \Exception) {
            $this->exceptionLogger?->error($data->getMessage(), ['exception' => $data]);
        } else {
            $this->logToFile($output, $type);
        }

        /** @var PaymentMessage $message */
        $message = PaymentMessage::create()->update($output);
        $message->write();

        $this->payment->Messages()->add($message);

        return $message;
    }

    /**
     * Helper function for logging gateway requests
     *
     * Error message types are logged as "error", everything else as "info". Extensions can change the level
     * with the `updateLogLevel` hook (or set it to `null` to not log the message at all; the payment message
     * itself is always stored). See docs/en/Logging.md.
     *
     * @param mixed $data Data to log.
     * @param string $type Message type string.
     */
    protected function logToFile(mixed $data, string $type = ''): void
    {
        $level = $this->getLogLevel($data, $type);
        if ($level === null) {
            return;
        }

        $this->logger?->log(
            $level,
            // Log title
            sprintf('%s (%s)', $type, $this->payment->Gateway),
            // Log context (just output the data)
            Logging::prepareForLogging($data)
        );
    }

    /**
     * The PSR-3 log level for a payment message, or null to not log it.
     *
     * @param mixed $data The message data (the same data that is stored on the payment message).
     * @param string $type Message type string.
     */
    protected function getLogLevel(mixed $data, string $type): ?string
    {
        $default = $this->isErrorMessageType($type) ? LogLevel::ERROR : LogLevel::INFO;

        // pass copies, so an extension can't change what is logged
        $level = $default;
        $messageType = $type;
        $messageData = $data;
        ErrorHandling::safeExtend($this, 'updateLogLevel', $level, $messageType, $messageData);

        if ($level === null) {
            return null;
        }

        // an unknown level would make the logger throw and stop the payment message from being written
        $levels = [
            LogLevel::EMERGENCY,
            LogLevel::ALERT,
            LogLevel::CRITICAL,
            LogLevel::ERROR,
            LogLevel::WARNING,
            LogLevel::NOTICE,
            LogLevel::INFO,
            LogLevel::DEBUG,
        ];
        return is_string($level) && in_array($level, $levels, true) ? $level : $default;
    }

    protected function isErrorMessageType(string $type): bool
    {
        return in_array($type, static::errorMessageTypesForLogging(), true);
    }

    /**
     * @return list<string>
     */
    protected static function errorMessageTypesForLogging(): array
    {
        static $cache = null;
        if ($cache === null) {
            $cache = array_merge(
                PurchaseService::ERROR_MESSAGE_TYPES,
                AuthorizeService::ERROR_MESSAGE_TYPES,
                CreateCardService::ERROR_MESSAGE_TYPES,
                CaptureService::ERROR_MESSAGE_TYPES,
                RefundService::ERROR_MESSAGE_TYPES,
                VoidService::ERROR_MESSAGE_TYPES,
                self::NOTIFICATION_ERROR_MESSAGE_TYPES
            );
        }
        return $cache;
    }

    /**
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @return GatewayFactory
     */
    public function getGatewayFactory()
    {
        if (!isset($this->gatewayFactory)) {
            $this->gatewayFactory = Injector::inst()->get('Omnipay\Common\GatewayFactory');
        }

        return $this->gatewayFactory;
    }

    /**
     * @param GatewayFactory|\PHPUnit\Framework\MockObject\MockObject $gatewayFactory
     *
     * @return $this
     */
    public function setGatewayFactory($gatewayFactory)
    {
        $this->gatewayFactory = $gatewayFactory;
        return $this;
    }

    /**
     * @param array<string, mixed> $data Credit card initial parameters.
     * @return \Omnipay\Common\CreditCard
     */
    protected function getCreditCard(array $data): CreditCard
    {
        return new CreditCard($data);
    }


    public function setExceptionLogger(?LoggerInterface $logger): static
    {
        $this->exceptionLogger = $logger;
        return $this;
    }


    public function getExceptionLogger(): ?LoggerInterface
    {
        return $this->exceptionLogger;
    }


    public function getLogger(): ?LoggerInterface
    {
        return $this->logger;
    }


    public function setLogger(?LoggerInterface $logger): static
    {
        $this->logger = $logger;
        return $this;
    }
}
