<?php

namespace Michel\AsxBundle;

use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;

// Server rendering of a screen: one template serves the first page (full HTML)
// and the next navigations (Twig blocks only, in the ASX envelope).
// The template declares its layout with {% block asx_layout %}: if the client displays another one,
// the whole "layout" block is sent instead of the requested blocks.
// $blocks = blocks to replace when the client already displays the screen (master-detail: the detail only);
// if its page does not hold them all, the "main" block is sent.
final class AsxRenderer
{
    public function __construct(
        private readonly Environment $twig,
        private readonly RequestStack $requestStack,
        private readonly string $path,
        private readonly ?AsxActions $actions = null,
    ) {
    }

    public function render(string $template, array $context = [], ?string $title = null, array $blocks = ['main'], int $status = 200): Response
    {
        $request = $this->requestStack->getMainRequest();
        $route = $request?->getPathInfo() ?? '/';
        // Screen reached by a token: shown again (F5, Back) by a token. A refused form shows no new screen
        if ($this->actions !== null && ($request?->attributes->get(AsxGateway::ACTION_ATTRIBUTE) ?? $request?->attributes->get(AsxGateway::ORIGIN_ATTRIBUTE)) !== null) {
            $isGet = $request->isMethod('GET');
            $route = $isGet || $status < 400 ? $this->actions->create($route, 'GET', $isGet ? $request->query->all() : []) : null;
        }
        $context += ['asx_path' => $this->path, 'asx_route' => $route, 'asx_title' => $title];

        if ($request === null || !$request->attributes->get(AsxGateway::ATTRIBUTE)) {
            return new Response($this->twig->render($template, $context), $status);
        }

        $wrapper = $this->twig->load($template);
        $layout = trim($wrapper->renderBlock('asx_layout', $context));
        $present = $request->attributes->get(AsxGateway::BLOCKS_ATTRIBUTE, []);
        if ($layout !== $request->attributes->get(AsxGateway::LAYOUT_ATTRIBUTE)) {
            $blocks = ['layout'];
        } elseif (array_diff($blocks, $present) !== []) {
            // Requested blocks missing from the client's page (it comes from another screen): whole screen
            $blocks = ['main'];
        }

        $html = [];
        foreach ($blocks as $block) {
            $html[$block] = $wrapper->renderBlock($block, $context);
        }

        return AsxResponse::page($route, $title, $layout, $html, $status);
    }
}
