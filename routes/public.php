<?php
declare(strict_types=1);

use Slim\Views\Twig;


return function ($app): void {
    // Public routes will be moved here.
    // Homepage
    $app->get('/', function ($request, $response, $args) {
        $view = Twig::fromRequest($request);

        return $view->render(
            $response,
            'pages/public/home.twig'
        );
    })->setName('home');

    // About page
    $app->get('/about', function ($request, $response, $args) {
        $view = Twig::fromRequest($request);

        return $view->render(
            $response,
            'pages/public/about.twig'
        );
    })->setName('about');

    // Contact page
    $app->get('/contact', function ($request, $response, $args) {
        $view = Twig::fromRequest($request);

        return $view->render(
            $response,
            'pages/public/contact.twig'
        );
    })->setName('contact');

};
