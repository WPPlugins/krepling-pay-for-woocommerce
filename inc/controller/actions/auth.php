<?php
defined('ABSPATH') || exit;

if (!function_exists('krepling_prepare_legacy_authenticated_checkout_markup_response')) {
    function krepling_prepare_legacy_authenticated_checkout_markup_response($context = 'checkout_auth_legacy_ajax')
    {
        if (
            function_exists('krepling_refresh_authenticated_user_detail_state') &&
            function_exists('krepling_wc_session_get') &&
            function_exists('krepling_wc_session_login_email') &&
            function_exists('krepling_wc_session_user_detail')
        ) {
            $sessionToken = trim((string) krepling_wc_session_get('token_info', ''));
            $sessionLoginEmail = krepling_wc_session_login_email();
            $sessionUserDetail = krepling_wc_session_user_detail();
            $sessionUserId = function_exists('krepling_wc_session_user_id')
                ? absint(krepling_wc_session_user_id())
                : 0;

            if (
                $sessionToken !== '' &&
                is_email($sessionLoginEmail) &&
                is_object($sessionUserDetail)
            ) {
                $refreshAuth = [
                    'token' => $sessionToken,
                    'login_email' => $sessionLoginEmail,
                    'user_detail' => $sessionUserDetail,
                ];

                if ($sessionUserId > 0) {
                    $refreshAuth['user_id'] = $sessionUserId;
                }

                krepling_refresh_authenticated_user_detail_state($refreshAuth);
            }
        }

        if (function_exists('krepling_new_legacy_checkout_maybe_attach_pending_address_for_authenticated_session')) {
            krepling_new_legacy_checkout_maybe_attach_pending_address_for_authenticated_session(
                $context . '_pending_address_finalize'
            );
        }

        if (function_exists('krepling_normalize_user_detail_payment_methods')) {
            $normalizedUserDetail = krepling_normalize_user_detail_payment_methods(
                krepling_wc_session_user_detail(),
                $context
            );

            if ($normalizedUserDetail) {
                krepling_store_user_detail_state($normalizedUserDetail);
            }
        }

        if (function_exists('krepling_regenerate_session_after_login')) {
            krepling_regenerate_session_after_login();
        }

        if (!did_action('woocommerce_load_cart_from_session') && function_exists('wc_load_cart')) {
            wc_load_cart();
        }

        if (function_exists('WC')) {
            $woocommerce = WC();

            if ($woocommerce) {
                if ((!isset($woocommerce->session) || !is_object($woocommerce->session)) && method_exists($woocommerce, 'initialize_session')) {
                    $woocommerce->initialize_session();
                }

                if ((!isset($woocommerce->cart) || !is_object($woocommerce->cart)) && method_exists($woocommerce, 'initialize_cart')) {
                    $woocommerce->initialize_cart();
                }

                if (isset($woocommerce->cart) && is_object($woocommerce->cart) && method_exists($woocommerce->cart, 'get_cart')) {
                    $woocommerce->cart->get_cart();
                }
            }
        }

        return krepling_json_response(array(
            'status' => 1,
            'html'   => function_exists('krepling_get_new_legacy_payment_markup')
                ? krepling_get_new_legacy_payment_markup()
                : krepling_get_payment_markup(),
        ));
    }
}

function krepling_dispatch_auth_action($requestAction)
{
    $actionResponse = null;

    switch ($requestAction) {

    case 'lookupSmartIdentifier':
        $rawIdentifier = krepling_request_raw_string('identifier');
        $normalizedHint = krepling_request_raw_string('normalized_identifier');
        $countryIso2 = krepling_request_string('country_iso2');
        $resolvedIdentifier = krepling_normalize_smart_identifier(
            $rawIdentifier,
            $normalizedHint,
            $countryIso2
        );

        if (!$resolvedIdentifier) {
            krepling_validation_error('Enter a valid email address or phone number');
        }

        $lookupResult = krepling_lookup_smart_identifier($resolvedIdentifier);

        // record whether a recognized customer was offered
        // passwordless authentication, so the one-time-payment charge payload can
        // report the guest-fallback outcome. Overwritten on each lookup so it
        // always reflects the current identifier (unrecognized -> false).
        if (function_exists('krepling_wc_session_set')) {
            krepling_wc_session_set(
                'krepling_passwordless_auth_started',
                !empty($lookupResult['recognized'])
            );
        }

        $actionResponse = krepling_json_response($lookupResult);
        break;

    case 'sendSmartIdentifierOtp':
        $rawIdentifier = krepling_request_raw_string('identifier');
        $normalizedHint = krepling_request_raw_string('normalized_identifier');
        $countryIso2 = krepling_request_string('country_iso2');
        $requestedChannel = krepling_normalize_smart_identifier_channel(
            krepling_request_string('requested_channel')
        );
        $resolvedIdentifier = krepling_normalize_smart_identifier(
            $rawIdentifier,
            $normalizedHint,
            $countryIso2
        );

        if (!$resolvedIdentifier) {
            krepling_validation_error('Enter a valid email address or phone number');
        }

        if ($requestedChannel !== '') {
            $resolvedIdentifier['requested_channel'] = $requestedChannel;
        }

        $actionResponse = krepling_json_response(
            krepling_send_smart_identifier_otp($resolvedIdentifier)
        );
        break;

    case 'verifySmartIdentifierOtp':
        $otpValue = krepling_request_digits('otp');
        $browserName = krepling_validate_browser_name(krepling_request_string('browser_name'));

        if (!krepling_is_valid_otp($otpValue)) {
            krepling_validation_error('Enter 6-digit code');
        }

        $actionResponse = krepling_json_response(
            krepling_verify_smart_identifier_otp($otpValue, $browserName)
        );
        break;

    case 'getSignupEmailOtp':
        $signupEmail = krepling_request_email('email');

        if (!krepling_is_valid_email_address($signupEmail)) {
            krepling_validation_error('Enter a valid email address');
        }

        $upstream = krepling_service_private_upstream(
            '/checkout/signup/send-email-otp',
            array(
                'Email' => str_replace(' ', '', $signupEmail),
            )
        );

        $actionResponse = krepling_service_status_message_response(
            $upstream,
            'Unable to send OTP.'
        );
        break;

    // Verify signup email address otp
    case 'verifyOTP':
        $otpEmail = krepling_request_email('email');

        if (
            !$otpEmail &&
            is_object(krepling_wc_session_user_detail()) &&
            isset(krepling_wc_session_user_detail()->userVM->email)
        ) {
            $otpEmail = sanitize_email((string) krepling_wc_session_user_detail()->userVM->email);
        }

        if (!krepling_is_valid_email_address($otpEmail)) {
            krepling_validation_error('Enter a valid email address');
        }

        $otpValue = krepling_request_digits('otp');

        if (!krepling_is_valid_otp($otpValue)) {
            krepling_validation_error('Enter 6-digit code');
        }

        $upstream = krepling_service_private_upstream(
            '/checkout/signup/verify-email-otp',
            array(
                'Email'      => $otpEmail,
                'OtpByEmail' => $otpValue,
            )
        );

        $actionResponse = krepling_service_status_message_response(
            $upstream,
            'Verification failed. Please try again.'
        );
        break;

    // First form of signup for basic details

    case 'newUserSignup':
        $signupValidationExtra = ['card_details_status' => 1];
        krepling_validate_wc_checkout_required_order_fields($signupValidationExtra, ['require_phone' => false]);
        $signupEmail = krepling_request_email('email');
        $signupPhone = krepling_request_digits('mobile');
        $signupCountryCode = krepling_request_string('countryCode');
        $signupIdentifierType = krepling_request_string('identifier_type');
        $signupNormalizedIdentifier = krepling_request_raw_string('normalized_identifier');
        $signupIdentifierCountryIso2 = krepling_request_string('country_iso2');
        $signupIdentifierDialCode = krepling_request_string('identifier_dial_code');
        $rememberEmail = krepling_request_bool('is_checked');
        $isSameBillingShipping = krepling_request_bool('is_sameBillingShipping');
        $companyName = krepling_request_string('companyName');
        $productCartName = krepling_request_string('productCartName');
        $cartAmounts = function_exists('krepling_current_charge_amounts')
            ? krepling_current_charge_amounts()
            : krepling_current_cart_amounts();
        $chargeCurrency = function_exists('krepling_current_charge_currency')
            ? krepling_current_charge_currency()
            : strtoupper((string) get_woocommerce_currency());
        $signupIdentifier = krepling_validate_account_identifier_state(
            krepling_resolve_account_identifier_state(
                $signupEmail,
                $signupPhone,
                $signupIdentifierDialCode !== '' ? $signupIdentifierDialCode : $signupCountryCode,
                $signupIdentifierType,
                $signupNormalizedIdentifier,
                $signupIdentifierCountryIso2
            ),
            $signupValidationExtra
        );

        $signupEmail = $signupIdentifier['email'];
        $signupPhone = $signupIdentifier['phone'];
        $signupCountryCode = $signupIdentifier['country_code'];

        $checkoutEmail = krepling_request_email('billing_email');
        if (!krepling_is_valid_email_address($checkoutEmail) && function_exists('WC')) {
            $checkoutEmail = sanitize_email((string) WC()->customer->get_billing_email());
        }

        $checkoutPhone = krepling_request_digits('billing_phone');
        if ($checkoutPhone === '' && function_exists('WC')) {
            $checkoutPhone = preg_replace('/\D+/', '', (string) WC()->customer->get_billing_phone());
        }

        $checkoutBillingCountry = krepling_request_string('billing_country');
        if ($checkoutBillingCountry === '' && function_exists('WC')) {
            $checkoutBillingCountry = (string) WC()->customer->get_billing_country();
        }

        $checkoutCountryCode = krepling_country_dial_code_from_iso2($checkoutBillingCountry);
        $checkoutFirstName = krepling_request_string('billing_first_name');
        if ($checkoutFirstName === '' && function_exists('WC')) {
            $checkoutFirstName = sanitize_text_field((string) WC()->customer->get_billing_first_name());
        }

        $checkoutLastName = krepling_request_string('billing_last_name');
        if ($checkoutLastName === '' && function_exists('WC')) {
            $checkoutLastName = sanitize_text_field((string) WC()->customer->get_billing_last_name());
        }

        if ($krepling_api_keys['hide_Address'] != 'yes') {
            $fullName = krepling_request_string('first_last_name');
            $shippingAddress = krepling_normalize_address_payload(
                krepling_request_string('delivery_address_1'),
                krepling_request_string('delivery_address_2'),
                krepling_request_string('city'),
                krepling_request_string('state'),
                krepling_request_string('countryManually'),
                krepling_request_string('zip_code')
            );

            $billingAddressData = $isSameBillingShipping
                ? krepling_copy_billing_address_from_shipping($shippingAddress)
                : krepling_normalize_address_payload(
                    krepling_request_string('billingAddress'),
                    krepling_request_string('billingAddress1'),
                    krepling_request_string('billingCity'),
                    krepling_request_string('billingState'),
                    krepling_request_string('billingCountry'),
                    krepling_request_string('billingZip')
                );
        } else {
            $fullName = trim(WC()->customer->get_first_name() . ' ' . WC()->customer->get_last_name());
            $shippingAddress = krepling_wc_customer_address_payload('shipping');
            $billingAddressData = krepling_wc_customer_address_payload('billing');
        }

        if (!krepling_is_valid_name($fullName)) {
            krepling_validation_error('Enter your full name', $signupValidationExtra);
        }

        $shippingAddress = krepling_validate_address_payload($shippingAddress, 'shipping', $signupValidationExtra);
        $billingAddressData = krepling_validate_address_payload($billingAddressData, 'billing', $signupValidationExtra);

        $validatedCard = krepling_validate_card_payload(
            krepling_request_string('card_number'),
            krepling_request_string('card_validity_date'),
            krepling_request_string('card_cvv_number'),
            krepling_request_string('cardHolderName'),
            krepling_request_string('paymentCardType'),
            $signupValidationExtra
        );

        $encryptionKey = hash('sha256', (string) $krepling_api_keys['merchant_id'], true);
        $encryptData = static function ($plaintext, $key) {
            $ivLength = openssl_cipher_iv_length('AES-256-CBC');
            $iv = openssl_random_pseudo_bytes($ivLength);
            $cipherText = openssl_encrypt((string) $plaintext, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv);
            return base64_encode($iv . $cipherText);
        };

        $nameParts = preg_split('/\s+/', trim((string) $fullName), 2);
        $kreplingFirstName = sanitize_text_field((string) ($nameParts[0] ?? ''));
        $kreplingLastName = sanitize_text_field((string) ($nameParts[1] ?? ''));
        $saveUserFirstName = $kreplingFirstName !== '' ? $kreplingFirstName : $checkoutFirstName;
        $saveUserLastName = $kreplingLastName !== '' ? $kreplingLastName : $checkoutLastName;

        $accountIdentifierPayload = krepling_account_identifier_payload_fields($signupIdentifier);
        $signupIdentifierType = (string) ($signupIdentifier['identifier_type'] ?? '');
        $saveUserEmail = $signupIdentifierType === 'email' ? (string) $signupEmail : '';
        if ($saveUserEmail === '' && krepling_is_valid_email_address($checkoutEmail)) {
            $saveUserEmail = (string) $checkoutEmail;
        }
        $saveUserPhone = $signupIdentifierType === 'phone' ? (string) $signupPhone : '';
        $saveUserCountryCode = $signupIdentifierType === 'phone' ? (string) $signupCountryCode : '';
        $saveUserPhoneNumber = '';
        if ($signupIdentifierType === 'phone') {
            $saveUserPhoneNumber = trim((string) ($signupIdentifier['phone_e164'] ?? ''));

            if (
                $saveUserPhoneNumber === '' &&
                $saveUserPhone !== '' &&
                $saveUserCountryCode !== '' &&
                function_exists('krepling_build_phone_e164')
            ) {
                $saveUserPhoneNumber = (string) krepling_build_phone_e164($saveUserPhone, $saveUserCountryCode);
            }

            if ($saveUserPhoneNumber === '' && $saveUserPhone !== '') {
                $saveUserPhoneNumber = $saveUserPhone;
            }
        }
        $legacySignupSnapshot = [
            "Id" => 0,
            "EmailId" => $saveUserEmail,
            "Phone" => $saveUserPhone,
            "CountryCode" => $saveUserCountryCode,
            "FullName" => $fullName,
            "CompanyFullName" => $companyName,
            "CardHolderName" => $validatedCard['card_holder_name'],
            "CardNumber" => $encryptData($validatedCard['number'], $encryptionKey),
            "CardValidityDate" => $encryptData($validatedCard['expiry'], $encryptionKey),
            "CardCVVNumber" => $encryptData($validatedCard['cvv'], $encryptionKey),
            "Password" => null,
            "MerchantId" => (string) $krepling_api_keys['merchant_id'],
            "SecretKey" => (string) $krepling_api_keys['secret_id'],
            "SwitchStatus" => $rememberEmail,
            "UserName" => null,
            "Address" => "",
            "Address2" => "",
            "Email" => null,
            "Currency" => $chargeCurrency,
            "Amount" => (string) $cartAmounts['total'],
            "IsDefault" => false,
            "AddressId" => null,
            "CardType" => $validatedCard['card_type'],
            "Price" => (float) $cartAmounts['total'],
            "Size" => 0,
            "ProductName" => $productCartName,
            "Quantity" => (int) $krepling_count_product,
            "CheckoutAddress" => null,
            "StreetAddress1" => "",
            "SecondAddress1" => "",
            "Country1" => "",
            "StreetAddress2" => "",
            "SecondAddress2" => "",
            "Country2" => "",
            "StreetAddress3" => "",
            "SecondAddress3" => "",
            "Country3" => "",
            "CardHolderFullName" => $validatedCard['card_holder_name'],
            "SubTotal" => (float) $cartAmounts['subtotal'],
            "Shipping" => (float) $cartAmounts['shipping'],
            "Total" => (float) $cartAmounts['total'],
            "FromLogin" => "No",
            "DeliveryAddress1" => $shippingAddress['streetAddress1'],
            "DeliveryAddress2" => $shippingAddress['streetAddress2'],
            "City" => $shippingAddress['city'],
            "State" => $shippingAddress['state'],
            "ZipCode" => $shippingAddress['zipCode'],
            "Country" => $shippingAddress['country'],
            "BillingAddress" => $isSameBillingShipping,
            "BillingAddress1" => $billingAddressData['streetAddress1'],
            "BillingAddress2" => $billingAddressData['streetAddress2'],
            "BillingZip" => $billingAddressData['zipCode'],
            "BillingCity" => $billingAddressData['city'],
            "BillingState" => $billingAddressData['state'],
            "BillingCountry" => $billingAddressData['country'],
            "IsPhoneVerified" => true,
            "IsEmailVerified" => true,
            "PhoneSetDefault" => false,
            "EmailSetDefault" => false,
            "CurrencySymbol" => function_exists('krepling_checkout_source_currency_symbol')
                ? krepling_checkout_source_currency_symbol()
                : get_woocommerce_currency_symbol(),
            "IdentifierType" => $accountIdentifierPayload['IdentifierType'] ?? null,
            "Identifier" => $accountIdentifierPayload['Identifier'] ?? null,
            "NormalizedIdentifier" => $accountIdentifierPayload['NormalizedIdentifier'] ?? null,
            "PhoneE164" => $accountIdentifierPayload['PhoneE164'] ?? null,
            "IdentifierCountryIso2" => $accountIdentifierPayload['IdentifierCountryIso2'] ?? null,
            "CheckoutBillingFirstName" => $checkoutFirstName,
            "CheckoutBillingLastName" => $checkoutLastName,
            "CheckoutBillingEmail" => "",
            "CheckoutBillingPhone" => "",
            "CheckoutBillingCountry" => $checkoutBillingCountry,
            "CheckoutCountryCode" => $checkoutCountryCode,
        ];

        $saveUserData = [
            "Email" => $saveUserEmail,
            "FirstName" => $saveUserFirstName,
            "LastName" => $saveUserLastName,
            "PhoneNumber" => $saveUserPhoneNumber,
            "CountryCode" => $saveUserCountryCode,
            "Password" => "",
            "IsEmailVerified" => true,
            "EmailVerificationToken" => "",
            "Metadata" => [
                "source" => "woocommerce_legacy_checkout",
                "identifier_type" => (string) ($signupIdentifier['identifier_type'] ?? ''),
                "normalized_identifier" => (string) ($signupIdentifier['normalized_identifier'] ?? ''),
                "legacy_signup_payload" => $legacySignupSnapshot,
            ],
        ];

        $saveNewUserUrl = '/checkout/signup/create-user';

        krepling_debug_log('newUserSignup identifier_context', array(
            'identifier_type' => (string) ($signupIdentifier['identifier_type'] ?? ''),
            'normalized_identifier' => (string) ($signupIdentifier['normalized_identifier'] ?? ''),
            'email' => (string) $signupEmail,
            'phone' => (string) $signupPhone,
            'country_code' => (string) $signupCountryCode,
            'billing_email' => (string) $checkoutEmail,
            'billing_phone' => (string) $checkoutPhone,
            'billing_country' => (string) $checkoutBillingCountry,
                'save_user_flags' => array(
                    'IsEmailVerified' => !empty($saveUserData['IsEmailVerified']),
                    'IsPhoneVerified' => !empty($legacySignupSnapshot['IsPhoneVerified']),
                    'Email' => isset($saveUserData['Email']) ? (string) $saveUserData['Email'] : null,
                    'PhoneNumber' => isset($saveUserData['PhoneNumber']) ? (string) $saveUserData['PhoneNumber'] : null,
                    'EmailId' => isset($legacySignupSnapshot['EmailId']) ? (string) $legacySignupSnapshot['EmailId'] : null,
                    'Phone' => isset($legacySignupSnapshot['Phone']) ? (string) $legacySignupSnapshot['Phone'] : null,
                    'CountryCode' => isset($legacySignupSnapshot['CountryCode']) ? (string) $legacySignupSnapshot['CountryCode'] : null,
                    'IdentifierType' => isset($legacySignupSnapshot['IdentifierType']) ? (string) $legacySignupSnapshot['IdentifierType'] : null,
                    'Identifier' => isset($legacySignupSnapshot['Identifier']) ? (string) $legacySignupSnapshot['Identifier'] : null,
                    'NormalizedIdentifier' => isset($legacySignupSnapshot['NormalizedIdentifier']) ? (string) $legacySignupSnapshot['NormalizedIdentifier'] : null,
                ),
        ));

        krepling_debug_log('newUserSignup email_verification_token', array(
            'EmailVerificationToken' => isset($saveUserData['EmailVerificationToken'])
                ? $saveUserData['EmailVerificationToken']
                : null,
        ));
        krepling_debug_log('newUserSignup saveUserData', krepling_mask_sensitive($saveUserData));
        krepling_debug_log('newUserSignup request_endpoint', array(
            'method' => 'POST',
            'path' => $saveNewUserUrl,
            'base' => function_exists('krepling_services_get_base') ? krepling_services_get_base() : '',
            'has_authorization' => true,
        ));

        $response = krepling_services_json_request(
            'POST',
            $saveNewUserUrl,
            $saveUserData,
            true
        );

        $decodedResponse = null;
        $responseCode = 500;
        $responseBody = '';

        if (is_wp_error($response)) {
            krepling_debug_log('newUserSignup wp_error', array(
                'message' => $response->get_error_message(),
                'code'    => $response->get_error_code(),
            ));
        } else {
            $responseCode = wp_remote_retrieve_response_code($response);
            $responseBody = wp_remote_retrieve_body($response);

            krepling_debug_log('newUserSignup final_http_code', $responseCode);
            krepling_debug_log('newUserSignup final_body', $responseBody);

            $decodedResponse = json_decode($responseBody, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                krepling_debug_log('newUserSignup json_decode_error', json_last_error_msg());
            }
        }

        $decodedResponseData = array();
        $decodedStatus = null;
        $decodedMessage = '';

        if (is_array($decodedResponse)) {
            $decodedResponseData = isset($decodedResponse['data']) && is_array($decodedResponse['data'])
                ? $decodedResponse['data']
                : $decodedResponse;
            $decodedStatus = isset($decodedResponseData['status'])
                ? (int) $decodedResponseData['status']
                : (isset($decodedResponse['status']) ? (int) $decodedResponse['status'] : null);
            $decodedMessage = !empty($decodedResponseData['message'])
                ? (string) $decodedResponseData['message']
                : (!empty($decodedResponse['message']) ? (string) $decodedResponse['message'] : '');

            if (
                $decodedMessage === '' &&
                !empty($decodedResponse['detail']) &&
                is_array($decodedResponse['detail'])
            ) {
                $firstDetail = $decodedResponse['detail'][0] ?? null;
                if (is_array($firstDetail)) {
                    $detailLocation = '';
                    if (!empty($firstDetail['loc']) && is_array($firstDetail['loc'])) {
                        $detailLocation = implode('.', array_map('strval', $firstDetail['loc']));
                    }

                    $detailMessage = !empty($firstDetail['msg'])
                        ? (string) $firstDetail['msg']
                        : 'Request validation failed.';

                    $decodedMessage = $detailLocation !== ''
                        ? $detailLocation . ': ' . $detailMessage
                        : $detailMessage;
                }
            }
        }

        krepling_debug_log('newUserSignup normalized_response', array(
            'http_code' => (int) $responseCode,
            'decoded_status' => $decodedStatus,
            'decoded_message' => $decodedMessage,
            'top_level_keys' => is_array($decodedResponse) ? array_keys($decodedResponse) : array(),
            'data_keys' => is_array($decodedResponseData) ? array_keys($decodedResponseData) : array(),
            'top_level_success' => is_array($decodedResponse) ? !empty($decodedResponse['success']) : false,
            'data_success' => is_array($decodedResponseData) ? !empty($decodedResponseData['success']) : false,
            'masked_response' => is_array($decodedResponse) ? krepling_mask_sensitive($decodedResponse) : null,
        ));

        $apiSucceeded = (
            is_array($decodedResponse) &&
            $responseCode >= 200 &&
            $responseCode < 300 &&
            (
                $decodedStatus === null ||
                in_array($decodedStatus, array(1, 200, 201), true) ||
                !empty($decodedResponseData['success']) ||
                !empty($decodedResponse['success'])
            )
        );

        if ($apiSucceeded && $rememberEmail && krepling_is_valid_email_address($signupEmail)) {
            krepling_set_cookie('krepling_user_email', $signupEmail, time() + (86400 * 14));
            krepling_clear_legacy_password_cookie();
        }

        $orderEmail = $signupEmail !== '' ? $signupEmail : $checkoutEmail;
        $orderPhone = $signupPhone !== '' ? $signupPhone : $checkoutPhone;
        $orderCountryCode = $signupCountryCode !== '' ? $signupCountryCode : $checkoutCountryCode;

        $placeOrderData = [
            'deliveryAddress' => $shippingAddress['streetAddress1'],
            'deliveryAddress1' => $shippingAddress['streetAddress2'],
            'deliveryZipCode' => $shippingAddress['zipCode'],
            'deliveryState' => $shippingAddress['state'],
            'deliveryCity' => $shippingAddress['city'],
            'deliveryCountry' => $shippingAddress['country'],
            'billingAddress' => $billingAddressData['streetAddress1'],
            'billingAddress1' => $billingAddressData['streetAddress2'],
            'billingZipCode' => $billingAddressData['zipCode'],
            'billingState' => $billingAddressData['state'],
            'billingCity' => $billingAddressData['city'],
            'billingCountry' => $billingAddressData['country'],
            'email' => $orderEmail,
            'phone_number' => $orderPhone,
            'country_code' => $orderCountryCode,
            'full_name' => $fullName
        ];

        $orderData = null;
        if ($apiSucceeded) {
            $orderData = krepling_Create_Custom_order($placeOrderData);
            krepling_debug_log('newUserSignup success_context', array(
                'http_code' => (int) $responseCode,
                'decoded_status' => $decodedStatus,
                'decoded_message' => $decodedMessage,
                'identifier_type' => (string) ($signupIdentifier['identifier_type'] ?? ''),
                'normalized_identifier' => (string) ($signupIdentifier['normalized_identifier'] ?? ''),
                'order_email' => $orderEmail,
                'order_phone' => $orderPhone,
                'thankyou_url' => isset($orderData['thankyou_url']) ? (string) $orderData['thankyou_url'] : null,
            ));
        }

        if ($apiSucceeded) {
            $result = [
                'status' => 1,
                'message' => $decodedMessage !== '' ? $decodedMessage : 'Payment Successful',
                'card_details_status' => $payment_card_status,
                'thankyou_url' => $orderData['thankyou_url'] ?? null
            ];
        } else {
            krepling_debug_log('newUserSignup failure_context', array(
                'http_code' => (int) $responseCode,
                'decoded_status' => $decodedStatus,
                'decoded_message' => $decodedMessage,
                'identifier_type' => (string) ($signupIdentifier['identifier_type'] ?? ''),
                'normalized_identifier' => (string) ($signupIdentifier['normalized_identifier'] ?? ''),
                'IsEmailVerified' => !empty($saveUserData['IsEmailVerified']),
                'IsPhoneVerified' => !empty($legacySignupSnapshot['IsPhoneVerified']),
            ));

            $result = [
                'status' => $decodedStatus !== null ? $decodedStatus : ($responseCode ?: 500),
                'message' => $decodedMessage !== ''
                    ? $decodedMessage
                    : (!empty($responseBody) ? $responseBody : 'Payment failed'),
                'card_details_status' => $payment_card_status,
                'thankyou_url' => null
            ];
        }

        $actionResponse = krepling_json_response($result);
        break;

    // login API
    case 'user_login':
        $loginEmail = krepling_request_email('user_email');
        $loginPassword = krepling_request_raw_string('user_password');
        $browserName = krepling_validate_browser_name(krepling_request_string('browser_name'));

        if (!krepling_is_valid_email_address($loginEmail)) {
            krepling_validation_error('Enter your valid email address');
        }

        if ($loginPassword === '') {
            krepling_validation_error('Enter your password');
        }

        $device_json = krepling_Get_Device_Data(KREPLING_IP_ADDRESS_API);
        $device_data = json_decode($device_json);

        $localIP = getHostByName(getHostName());
        $device = array(
            'ip'       => $localIP,
            'city'     => isset($device_data->city) ? $device_data->city : '',
            'region'   => isset($device_data->region) ? $device_data->region : '',
            'country'  => isset($device_data->country) ? $device_data->country : '',
            'loc'      => isset($device_data->loc) ? $device_data->loc : '',
            'org'      => isset($device_data->org) ? $device_data->org : '',
            'postal'   => isset($device_data->postal) ? $device_data->postal : '',
            'timezone' => isset($device_data->timezone) ? $device_data->timezone : '',
        );

        $deviceLocationParts = array_filter(array(
            $device['city'],
            $device['region'],
            $device['country'],
        ));
        $deviceLocation = implode(', ', $deviceLocationParts);

        $upstream = krepling_service_private_upstream(
            '/account/login',
            array(
                'UserName'   => $loginEmail,
                'Password'   => $loginPassword,
                'RememberMe' => false,
                'Browser'    => $browserName,
                'Id'         => 0,
                'userAgent'  => wp_json_encode($device),
            )
        );

        if (krepling_service_extract_status($upstream, 500) === 1) {
            krepling_store_authenticated_user_session_from_service(
                $upstream,
                $browserName,
                $deviceLocation,
                $loginEmail
            );
        }

        $actionResponse = krepling_service_status_message_response(
            $upstream,
            'Unable to sign in.'
        );
        break;

    case 'userLogout':
        krepling_destroy_current_session();
        $actionResponse = krepling_json_response(array(
            'status'  => 1,
            'message' => "You've been signed out",
        ));
        break;

    case 'getUserDetails':
        $auth = krepling_require_checkout_authentication();

        $upstream = krepling_service_private_upstream(
            '/account/user-details',
            array(
                'Email'     => $auth['login_email'],
                'UserToken' => $auth['token'],
            )
        );

        if (
            isset($upstream['status']) &&
            (int) $upstream['status'] === 200 &&
            !empty($upstream['user_detail'])
        ) {
            $userDetailObject = json_decode(wp_json_encode($upstream['user_detail']));
            if ($userDetailObject) {
                krepling_store_user_detail_state($userDetailObject);
            }

            $frontendUserDetail = krepling_wc_session_user_detail();
            if (function_exists('krepling_normalize_user_detail_payment_methods')) {
                $frontendUserDetail = krepling_normalize_user_detail_payment_methods(
                    $frontendUserDetail,
                    'checkout_auth_ajax'
                );
            }

            $actionResponse = krepling_json_response(array(
                'status'   => 200,
                'userData' => $frontendUserDetail,
            ));
        } else {
            $status = isset($upstream['status']) ? (int) $upstream['status'] : 440;

            if (in_array($status, [401, 440], true)) {
                krepling_destroy_current_session();
            }

            $actionResponse = krepling_json_response(array(
                'status'  => $status,
                'message' => !empty($upstream['message'])
                    ? $upstream['message']
                    : 'You took too long on your account. Please sign in again',
            ));
        }
        break;

    case 'getSessionAuthenticatedMarkup':
        krepling_require_checkout_authentication();

        $actionResponse = krepling_prepare_legacy_authenticated_checkout_markup_response(
            'checkout_auth_session_ajax'
        );
        break;

    case 'getLegacyAuthenticatedMarkup':
        $auth = krepling_require_checkout_authentication();

        $upstream = krepling_service_private_upstream(
            '/account/user-details',
            array(
                'Email'     => $auth['login_email'],
                'UserToken' => $auth['token'],
            )
        );

        if (
            isset($upstream['status']) &&
            (int) $upstream['status'] === 200 &&
            !empty($upstream['user_detail'])
        ) {
            $userDetailObject = json_decode(wp_json_encode($upstream['user_detail']));
            if ($userDetailObject) {
                krepling_store_user_detail_state($userDetailObject);
            }

            $actionResponse = krepling_prepare_legacy_authenticated_checkout_markup_response(
                'checkout_auth_legacy_ajax'
            );
        } else {
            $status = isset($upstream['status']) ? (int) $upstream['status'] : 440;

            if (in_array($status, [401, 440], true)) {
                krepling_destroy_current_session();
            }

            $actionResponse = krepling_json_response(array(
                'status'  => $status,
                'message' => !empty($upstream['message'])
                    ? $upstream['message']
                    : 'Unable to load your saved checkout details.',
            ));
        }
        break;

    case 'change_user_password':
        $auth = krepling_require_checkout_authentication();
        $oldPassword = krepling_request_raw_string('OldPassword');
        $newPassword = krepling_request_raw_string('NewPassword');
        $confirmPassword = krepling_request_raw_string('ReNewPassword');

        if ($oldPassword === '') {
            krepling_validation_error('Enter your old password');
        }

        if ($newPassword === '') {
            krepling_validation_error('Enter a new password');
        }

        if (!krepling_is_valid_password($newPassword)) {
            krepling_validation_error('Password contains atleast 6 characters, which have special character(!@#$%&*) and alphanumeric.');
        }

        if ($newPassword !== $confirmPassword) {
            krepling_validation_error("The new and confirmation password doesn't match");
        }

        $upstream = krepling_service_private_upstream(
            '/account/change-password',
            array(
                'Email'         => $auth['login_email'],
                'OldPassword'   => $oldPassword,
                'NewPassword'   => $newPassword,
                'ReNewPassword' => $confirmPassword,
                'UserToken'     => $auth['token'],
            )
        );

        if (krepling_service_extract_status($upstream, 500) === 1) {
            krepling_destroy_current_session();
        }

        $actionResponse = krepling_service_status_message_response(
            $upstream,
            'Unable to change password.'
        );
        break;

    case 'forgotAccountPassword':
        $forgotEmail = krepling_request_email('email');

        if (!krepling_is_valid_email_address($forgotEmail)) {
            krepling_validation_error('Enter your valid email address then click on forgot password link');
        }

        $upstream = krepling_service_private_upstream(
            '/account/forgot-password',
            array(
                'Email' => $forgotEmail,
            )
        );

        if (krepling_service_extract_status($upstream, 500) === 200) {
            krepling_destroy_current_session();
        }

        $actionResponse = krepling_service_status_message_response(
            $upstream,
            'Unable to send forgot password email.'
        );
        break;
    // Change Email address from  two factor authentication

        default:
            return null;
    }

    return $actionResponse;
}
