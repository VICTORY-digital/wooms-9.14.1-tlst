<?php

namespace WooMS\ProductsPrices;

if (!defined('ABSPATH')) {
  exit; // Exit if accessed directly
}

add_filter('wooms_product_update', __NAMESPACE__  . '\\product_chg_price', 10, 2);
add_filter('wooms_variation_save', __NAMESPACE__  . '\\product_chg_price', 10, 2);
add_action('admin_init', __NAMESPACE__  . '\\add_settings', 101);

/** Return the selected price record, keeping the distinction between zero and a missing price. */
function selected_price(array $row, $name): ?array
{
  $selected = null;
  if (array_key_exists('salePrices', $row) && !is_array($row['salePrices'])) {
    throw new \RuntimeException('wooms_price_invalid');
  }
  $prices = $row['salePrices'] ?? [];
  foreach ($prices as $item) {
    if ($name === '' || ($item['priceType']['name'] ?? '') === $name) {
      if (!is_array($item) || !is_numeric($item['value'] ?? null) || !is_finite((float) $item['value'])) {
        throw new \RuntimeException('wooms_price_invalid');
      }
      $selected = $item;
      break;
    }
  }
  if ($selected === null) {
    return null;
  }

  $identifiers = static function ($type) {
    $id = $type['id'] ?? null;
    $href = $type['meta']['href'] ?? null;
    $path = is_string($href) ? wp_parse_url($href, PHP_URL_PATH) : null;
    $href_id = is_string($path) ? basename($path) : '';
    $ids = is_string($id) && wp_is_uuid($id) ? [strtolower($id)] : [];
    if (wp_is_uuid($href_id)) {
      $ids[] = strtolower($href_id);
    }
    return array_unique($ids);
  };
  $type = $selected['priceType'] ?? [];
  $ids = $identifiers($type);
  foreach ($prices as $item) {
    $other = $item['priceType'] ?? [];
    $other_ids = $identifiers($other);
    $other_name = $other['name'] ?? '';
    // A name-only entry remains comparable. An entry without a usable identity or name is ambiguous.
    $same = $ids && $other_ids ? array_intersect($ids, $other_ids)
      : ($type['name'] ?? '') === $other_name || (!$other_ids && (!is_string($other_name) || $other_name === ''));
    if (!$same) {
      continue;
    }
    if (count($other_ids) > 1 || (!$other_ids && (isset($other['id']) || isset($other['meta']['href'])))
      || !is_numeric($item['value'] ?? null) || !is_finite((float) $item['value'])) {
      throw new \RuntimeException('wooms_price_invalid');
    }
    if ((float) $item['value'] !== (float) $selected['value']) {
      throw new \RuntimeException('wooms_price_conflict');
    }
  }
  return $selected;
}

function product_chg_price($product, $row)
{
  $selected = selected_price($row, (string) get_option('wooms_price_id'));
  if ($selected !== null && (float) $selected['value'] !== 0.0) {
    $value = apply_filters('wooms_product_price', (float) $selected['value'], $row, $product->get_id(), $selected);
    if (!is_numeric($value) || !is_finite((float) $value)) {
      throw new \RuntimeException('wooms_price_invalid');
    }
    $value = round((float) $value / 100, 2);
    if ($value == 0) {
      return $product;
    }
    $product->set_regular_price($value);
    $product->set_price($value);
  }
  return $product;
}

function add_settings()
{
  $key = 'wooms_price_id';
  register_setting('mss-settings', $key);
  add_settings_field(
    $id = 'wooms_price_id',
    $title = 'Тип Цены',
    $callback = function($args) {
      printf('<input type="text" name="%s" value="%s" />', $args['key'], $args['value']);
      echo '<p><small>Укажите наименование цены, если нужно выбрать специальный тип цен. При отсутствии выбранного типа цены текущая цена сохраняется.</small></p>';
    },
    $page = 'mss-settings',
    $section = 'woomss_section_other',
    $args = [
      'key' => $key,
      'value' => get_option($key),
    ]
  );
}
