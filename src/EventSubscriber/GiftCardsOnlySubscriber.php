<?php

namespace App\EventSubscriber;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class GiftCardsOnlySubscriber implements EventSubscriberInterface
{
    public function __construct(
        #[Autowire('%env(bool:GIFT_CARDS_ONLY)%')]
        private readonly bool $enabled,
        private readonly UrlGeneratorInterface $urls,
    ) {}

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::REQUEST => ['onRequest', 20]];
    }

    public function onRequest(RequestEvent $event): void
    {
        if (!$this->enabled || !$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $route = $request->attributes->get('_route');

        if (in_array($route, ['app_home', 'app_admin_dashboard'], true)
            && in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            $target = $route === 'app_home'
                ? 'app_gift_card_new'
                : 'app_admin_gift_card_index';

            $event->setResponse(new RedirectResponse($this->urls->generate($target)));
            return;
        }

        if (!in_array($route, [
            'app_gift_card_new',
            'app_gift_card_checkout_return',
            'app_gift_card_checkout_cancel',
            'app_gift_card_withdrawal',
            'app_gift_card_legal',
            'app_gift_card_stripe_webhook',
            'app_admin_gift_card_index',
            'app_admin_gift_card_show',
            'app_admin_gift_card_purchases',
            'app_admin_gift_card_contract_document',
            'app_admin_gift_card_consume',
            'app_admin_gift_card_retry_delivery',
            'app_admin_gift_card_refund',
            'app_admin_gift_card_reconcile',
            'app_admin_gift_card_withdrawal_index',
            'app_admin_gift_card_withdrawal_process',
            'app_admin_stripe_webhook_index',
            'app_admin_stripe_webhook_replay',
            'app_login',
            'app_logout',
        ], true)) {
            throw new NotFoundHttpException();
        }
    }
}
