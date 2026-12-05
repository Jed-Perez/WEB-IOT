<?php

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */
$routes->setAutoRoute(false);
$routes->get('/', 'LandingController::index');

$routes->get('login', 'AuthController::showLogin');
$routes->post('login', 'AuthController::login');
$routes->get('register', 'AuthController::showRegistration');
$routes->post('register', 'AuthController::register');
$routes->get('verify-email', 'AuthController::showEmailVerification');
$routes->post('verify-email', 'AuthController::verifyRegistrationEmail');
$routes->post('resend-verification', 'AuthController::resendRegistrationCode');
$routes->get('forgot-password', 'AuthController::showForgotPassword');
$routes->post('forgot-password', 'AuthController::requestPasswordReset');
$routes->post('verify-reset-otp', 'AuthController::verifyPasswordResetOtp');
$routes->get('reset-password', 'AuthController::showPasswordReset');
$routes->post('reset-password', 'AuthController::resetPassword');
$routes->post('logout', 'AuthController::logout');

$routes->get('dashboard', 'DashboardController::index');
$routes->post('dashboard/thresholds', 'DashboardController::updateThresholds');

$routes->group('api', static function ($routes) {
    $routes->get('dashboard', 'GreenhouseController::snapshot');
    $routes->get('history', 'GreenhouseController::history');
    $routes->get('history/export', 'GreenhouseController::export');
    $routes->get('reports', 'GreenhouseController::report');
    $routes->post('alerts/update', 'GreenhouseController::alert');
    $routes->post('actuators/command', 'GreenhouseController::command');
    $routes->post('devices/key', 'GreenhouseController::rotateKey');
    $routes->post('device/telemetry', 'GreenhouseController::ingest');
    $routes->get('device/commands', 'GreenhouseController::pending');
    $routes->post('device/commands/ack', 'GreenhouseController::acknowledge');
    $routes->post('device/state', 'GreenhouseController::reportState');
    $routes->get('users', 'UserController::index');
    $routes->post('users/save', 'UserController::save');
    $routes->post('users/delete', 'UserController::delete');
    $routes->post('security/confirm', 'SecurityController::confirm');
    $routes->post('security/logout-all', 'SecurityController::logoutAll');
    $routes->get('activity', 'SecurityController::activity');
    $routes->get('operations', 'SecurityController::operations');
    $routes->post('operations/run', 'SecurityController::runOperation');
});
