<?php declare(strict_types=1);

namespace MichaThemeV5\Subscriber;

use Shopware\Core\Content\Category\Service\NavigationLoaderInterface;
use Shopware\Core\Framework\Struct\ArrayStruct;
use Shopware\Storefront\Page\Navigation\NavigationPageLoadedEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Runde Kategorien Startseite - Header kommt in 6.7 per ESI, darum Hauptkategorien hier selbst laden
 * > page.extensions.mtHomeCats.items (max 8, Reihenfolge wie im Menue)
 */
class HomeCategoriesSubscriber implements EventSubscriberInterface
{
    private const MAX = 8;

    public function __construct(private readonly NavigationLoaderInterface $navigationLoader)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [NavigationPageLoadedEvent::class => 'onHome'];
    }

    public function onHome(NavigationPageLoadedEvent $event): void
    {
        if ($event->getRequest()->attributes->get('_route') !== 'frontend.home.page') {
            return;
        }
        $ctx = $event->getSalesChannelContext();
        $root = $ctx->getSalesChannel()->getNavigationCategoryId();
        try {
            $tree = $this->navigationLoader->load($root, $ctx, $root, 1);
        } catch (\Throwable) {
            return; // Startseite nie wegen Kacheln kaputt machen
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
        $event->getPage()->addExtension('mtHomeCats', new ArrayStruct(['items' => $items]));
    }
}
