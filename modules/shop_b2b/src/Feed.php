<?php
declare(strict_types=1);

namespace AgeCMS\Modules\shop_b2b;

use AgeCMS\{Config, Database, Seo};
use XMLWriter;

/** Прайс в формате YML: его берут Яндекс (Товары, Маркет, Директ), ВКонтакте, Авито, 2ГИС. Товаров в файле до 20 000. */
final class Feed
{
    public static function yml(): string
    {
        $site = Seo::siteUrl();
        $w = new XMLWriter();
        $w->openMemory();
        $w->startDocument('1.0', 'UTF-8');
        $w->startElement('yml_catalog');
        $w->writeAttribute('date', gmdate('Y-m-d\TH:i:s\Z'));
        $w->startElement('shop');
        $name = (string)Config::get('site_name', '') ?: (string)parse_url($site, PHP_URL_HOST);
        $w->writeElement('name', $name);
        $w->writeElement('company', $name);
        $w->writeElement('url', $site);
        $w->startElement('currencies');
        $w->startElement('currency');
        $w->writeAttribute('id', 'RUB');
        $w->writeAttribute('rate', '1');
        $w->endElement();
        $w->endElement();
        $w->startElement('categories');
        $categories = Catalog::categories();
        foreach ($categories + [0 => ['id' => 0, 'title' => 'Прочее', 'parent_id' => 0]] as $c) {
            $w->startElement('category');
            $w->writeAttribute('id', (string)((int)$c['id'] ?: 999999999));
            if ((int)$c['parent_id'] > 0) {
                $w->writeAttribute('parentId', (string)$c['parent_id']);
            }
            $w->text((string)$c['title']);
            $w->endElement();
        }
        $w->endElement();
        $w->startElement('offers');
        for ($page = 1; $page <= 40; $page++) {
            $items = Catalog::find('', 0, '', $page, 500)['items'];
            foreach ($items as $p) {
                $w->startElement('offer');
                $w->writeAttribute('id', (string)$p['id']);
                $w->writeAttribute('available', (int)$p['stock'] > 0 ? 'true' : 'false');
                $w->writeElement('name', (string)$p['title']);
                $w->writeElement('url', $site . '/katalog/' . $p['id']);
                $w->writeElement('price', number_format($p['price'] / 100, 2, '.', ''));
                $w->writeElement('currencyId', 'RUB');
                $w->writeElement('categoryId', (string)(isset($categories[$p['category_id']]) ? $p['category_id'] : 999999999));
                if ($p['image'] !== '') {
                    $w->writeElement('picture', str_starts_with((string)$p['image'], '/') ? $site . $p['image'] : (string)$p['image']);
                }
                $w->writeElement('vendorCode', (string)$p['sku']);
                if ($p['description'] !== '') {
                    $w->writeElement('description', mb_substr((string)$p['description'], 0, 3000));
                }
                foreach (Catalog::attrs($p) as $key => $value) {
                    $w->startElement('param');
                    $w->writeAttribute('name', (string)$key);
                    $w->text($value);
                    $w->endElement();
                }
                $w->endElement();
            }
            if (count($items) < 500) {
                break;
            }
        }
        $w->endElement();
        $w->endElement();
        $w->endElement();
        $w->endDocument();
        return $w->outputMemory();
    }
}
