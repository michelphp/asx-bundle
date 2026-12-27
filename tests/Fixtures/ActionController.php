<?php

namespace Test\Michel\AsxBundle\Fixtures;

use Michel\AsxBundle\AsxActions;
use Michel\AsxBundle\AsxResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class ActionController
{
    public function __construct(private readonly AsxActions $actions)
    {
    }

    // Prints two actions: a link, and a payment that runs only once
    public function page(): Response
    {
        return $this->ran(new Response($this->actions->create('/page').' '.$this->actions->create('/pay', 'POST')));
    }

    public function login(Request $request): Response
    {
        $request->getSession()->migrate(true);
        $request->getSession()->set('user', 'bob');

        return $this->page();
    }

    public function logout(Request $request): Response
    {
        $request->getSession()->invalidate();

        return $this->page();
    }

    public function pay(): Response
    {
        return $this->ran(new Response('paid'));
    }

    // Business status: the HTTP one is 200
    public function invalid(): Response
    {
        return $this->ran(AsxResponse::failure(422, 'Invalid.'));
    }

    public function broken(): Response
    {
        $this->ran(new Response());
        throw new \RuntimeException('broken');
    }

    public function missing(): Response
    {
        $this->ran(new Response());
        throw new NotFoundHttpException();
    }

    public function replay(): Response
    {
        return $this->ran(AsxResponse::redirect($this->actions->create('/page', 'GET', ['page' => 2])));
    }

    public function firewall(): Response
    {
        return $this->ran(new Response());
    }

    public function forbidden(): Response
    {
        return $this->ran(new Response());
    }

    private function ran(Response $response): Response
    {
        ActionMiddleware::$ran[] = 'controller';

        return $response;
    }
}
