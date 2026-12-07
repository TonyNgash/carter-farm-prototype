
<?php

use Slim\Views\Twig;

return function ($app) {

    
    // Homepage
    $app->get('/', function ($request, $response, $args) {
        $view = Twig::fromRequest($request);
        return $view->render($response, 'pages/public/home.twig');
    })->setName('home');

    // About page
    $app->get('/about', function ($request, $response, $args) {
        $view = Twig::fromRequest($request);
        return $view->render($response, 'pages/public/about.twig');
    })->setName('about');

    // Contact page
    $app->get('/contact', function ($request, $response, $args) {
        $view = Twig::fromRequest($request);
        return $view->render($response, 'pages/public/contact.twig');
    })->setName('contact');

    // Login page
    $app->get('/login', function ($request, $response, $args) {
        $view = Twig::fromRequest($request);
        return $view->render($response, 'pages/public/login.twig');
    })->setName('login');
    
    // Register page
    $app->get('/register', function ($request, $response, $args) {
        $view = Twig::fromRequest($request);
        return $view->render($response, 'pages/public/register.twig');
    })->setName('register');



};
