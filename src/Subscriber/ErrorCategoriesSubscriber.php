<?php declare(strict_types=1);

namespace MichaThemeV5\Subscriber;

use Shopware\Core\Content\Category\Service\NavigationLoaderInterface;
use Shopware\Storefront\Event\StorefrontRenderEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * 404 ohne Sackgasse - Hauptkategorien als Pillen
 * Fehlerseite hat in 6.7 keinen Header-Baum, darum hier laden > Twig-Variable mtErrorCats (max 6)
 */
class ErrorCategoriesSubscriber implements EventSubscriberInterface
{
    private const MAX = 6;

    public function __construct(private readonly NavigationLoaderInterface $navigationLoader)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [StorefrontRenderEvent::class => 'onRender'];
    }

    public function onRender(StorefrontRenderEvent $event): void
    {
        if (!str_contains($event->getView(), 'error-404')) {
            return;
        }
        $ctx = $event->getSalesChannelContext();
        $root = $ctx->getSalesChannel()->getNavigationCategoryId();
        try {
            $tree = $this->navigationLoader->load($root, $ctx, $root, 1);
        } catch (\Throwable) {
            return; // Fehlerseite nie wegen Pillen kaputt machen
        }
        $items = [];
        foreach ($tree->getTree() as $item) {
            $cat = $item->getCategory();
            if ($cat->getType() === 'link' && !$cat->getLinkType()) {
                continue;
            }
            $items[] = $cat;
            if (\count($items) >= self::MAX) {
                break;
            }
        }
        $event->setParameter('mtErrorCats', $items);
    }
}
