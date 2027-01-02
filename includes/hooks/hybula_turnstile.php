<?php
/**
 * Hybula WHMCS Turnstile Hook
 *
 * LICENSE: Licensed under the Apache License, Version 2.0 (the "License")
 * and the Commons Clause Restriction; you may not use this file except in
 * compliance with the License.
 *
 * @category   whmcs
 * @package    whmcs-turnstile
 * @author     Hybula Development <development@hybula.com>
 * @copyright  2023 Hybula B.V.
 * @license    https://github.com/hybula/whmcs-turnstile/blob/main/LICENSE.md
 * @link       https://github.com/hybula/whmcs-turnstile
 */

declare(strict_types=1);

if (! defined('WHMCS')) {
    die('This file cannot be accessed directly!');
}

if (! isset($_SESSION['adminid'])) {
    // Never base this decision on client-supplied values such as the Referer or request URI:
    // every protected POST must carry a valid token, unless the client is logged in and excluded.
    // The admin area (including its own dologin.php) is not protected by this hook.
    if (! defined('ADMINAREA') && ! empty($_POST) && ! (isset($_SESSION['uid']) && hybulaTurnstileExcludeLogin)) {
        $pageFile = strtolower(basename($_SERVER['SCRIPT_NAME'], '.php'));
        if (hybulaTurnstileEnabled &&
            (
                // Hooks run from init.php, before legacy shims such as dologin.php set their route and
                // include index.php, so the script name cannot be trusted to identify a login: any
                // client area POST carrying credentials is treated as one.
                (isset($_POST['username']) && isset($_POST['password']) && in_array('login', hybulaTurnstileLocations)) ||
                ($pageFile == 'register' && in_array('register', hybulaTurnstileLocations)) ||
                ($pageFile == 'contact' && in_array('contact', hybulaTurnstileLocations)) ||
                ($pageFile == 'submitticket' && isset($_POST['subject']) && in_array('ticket', hybulaTurnstileLocations)) ||
                // WHMCS reads the cart action from the request (GET or POST), so check both.
                ($pageFile == 'cart' && in_array('checkout', [$_GET['a'] ?? '', $_POST['a'] ?? ''], true) && in_array('checkout', hybulaTurnstileLocations)) ||
                // pwreset.php is the legacy shim for the password reset route.
                (in_array($pageFile, ['index', 'pwreset'], true) && isset($_POST['email']) && in_array('reset', hybulaTurnstileLocations))
            )
        ) {
            if (! isset($_POST['cf-turnstile-response']) || ! is_string($_POST['cf-turnstile-response'])) {
                unset($_SESSION['uid']);
                die('Missing captcha response in POST data!');
            }

            $curl = curl_init();
            curl_setopt_array($curl, [
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_CUSTOMREQUEST => 'POST',
                CURLOPT_FOLLOWLOCATION => 1,
                CURLOPT_HTTPHEADER => [
                    'Content-Type: application/json',
                ],
                CURLOPT_POSTFIELDS => json_encode([
                    'secret' => hybulaTurnstileSecret,
                    'response' => $_POST['cf-turnstile-response'],
                    'remoteip' => $_SERVER['REMOTE_ADDR']
                ]),
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 30,
                CURLOPT_URL => 'https://challenges.cloudflare.com/turnstile/v0/siteverify',
            ]);
            $result = curl_exec($curl);
            $httpCode = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);

            // Fail closed: only an explicit, successful verification lets the request through.
            // A network error, timeout, non-200 reply or unparseable body is treated as a failed challenge.
            $json = is_string($result) ? json_decode($result, true) : null;
            if ($httpCode !== 200 || ! is_array($json) || ($json['success'] ?? false) !== true) {
                unset($_SESSION['uid']);
                die(hybulaTurnstileError);
            }
        }
    }

    add_hook('ClientAreaFooterOutput', 1, function ($vars) {
        if (! hybulaTurnstileEnabled || (isset($_SESSION['uid']) && hybulaTurnstileExcludeLogin)) {
            return '';
        }
        $pageFile = basename($_SERVER['SCRIPT_NAME'], '.php');
        $widget = '<div class="cf-turnstile" data-sitekey="' . hybulaTurnstileSite . '" data-callback="javascriptCallback" data-theme="' . hybulaTurnstileTheme . '"></div>' . (hybulaTurnstileCredits ? '<a href="https://github.com/hybula/whmcs-turnstile" target="_blank"><small class="text-muted text-uppercase">Captcha integration by Hybula</small></a>' : '<!-- Captcha integration by Hybula (https://github.com/hybula/whmcs-turnstile) -->') . '<br><br>';

        // The user invite page has both a login and a register form, which post to index.php and are
        // verified by the login/reset checks above, so each form needs its own widget.
        // This only decides where the widget is shown; it never exempts a request from verification.
        $isInvitePage = ($vars['templatefile'] ?? '') === 'user-invite-accept'
            || strpos((string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH), '/invite/') !== false
            || strpos((string) ($_GET['rp'] ?? ''), '/invite/') === 0;
        if ($isInvitePage && array_intersect(['login', 'register', 'reset'], hybulaTurnstileLocations)) {
            return '<script>
        document.querySelectorAll(\'form\').forEach(function (form) {
            var submit = form.querySelector(\'button[type=submit],input[type=submit]\');
            if (submit && ! form.querySelector(\'.cf-turnstile\')) {
                var turnstileDiv = document.createElement("div");
                turnstileDiv.innerHTML = ' . json_encode($widget) . ';
                submit.parentNode.insertBefore(turnstileDiv, submit);
            }
        });
        </script>
        <script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>';
        }

        if (
            (in_array('login', hybulaTurnstileLocations) && $vars['pagetitle'] == $vars['LANG']['login']) ||
            (in_array('register', hybulaTurnstileLocations) && $pageFile == 'register') ||
            (in_array('contact', hybulaTurnstileLocations) && $pageFile == 'contact') ||
            (in_array('ticket', hybulaTurnstileLocations) && $pageFile == 'submitticket') ||
            (in_array('checkout', hybulaTurnstileLocations) && $pageFile == 'cart' && ($_GET['a'] ?? '') === 'checkout') ||
            (in_array('reset', hybulaTurnstileLocations) && $vars['pagetitle'] == $vars['LANG']['pwreset'])
        ) {
            return '<script>
        var turnstileDiv = document.createElement("div");
        turnstileDiv.innerHTML = ' . json_encode($widget) . ';
        if (document.querySelector(\'input[type=submit],#login,div.text-center > button[type=submit],#openTicketSubmit\')) {
            var form = document.querySelector(\'input[type=submit],#login,div.text-center > button[type=submit],#openTicketSubmit\').parentNode;
            form.insertBefore(turnstileDiv, document.querySelector(\'input[type=submit],#login,div.text-center > button[type=submit],#openTicketSubmit\'));
        }
        </script>
        <script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>';
        }
    });
}