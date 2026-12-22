<?php

namespace WooMS\ProductsHider;

defined('ABSPATH') || exit;

const HOOK_NAME = 'wooms_schedule_clear_old_products_walker';

add_action('init', function () {
  add_action(HOOK_NAME, __NAMESPACE__ . '\\walker');
  add_action('wooms_main_walker_started', __NAMESPACE__ . '\\remove_task_for_hide');
  add_action('wooms_tools_sections', __NAMESPACE__ . '\\display_state', 22);
});

// Keep the old AS callback and public readers. A session marker cannot authorize unpublishing.
function walker($state = [])
{
  return;
}

function get_session()
{
  return \WooMS\Products\get_state('session_id');
}

function add_task_for_hide()
{
  return;
}

function remove_task_for_hide()
{
  as_unschedule_all_actions(HOOK_NAME);
}

/**
 * Obtaining products with specific attributes
 *
 * @param int $offset
 */
function get_products_old_session()
{
  $session = get_session();
  if (empty($session)) {
    return false;
  }


  $args = array(
    'post_type' => ['product'],
	'post_status' => 'publish',
    'numberposts' => 30,
    'fields' => 'ids',

    'tax_query' => array(
      array(
        'taxonomy' => 'product_visibility',
        'terms' => array('exclude-from-catalog', 'exclude-from-search'),
        'field' => 'name',
        'operator' => 'NOT IN',
      ),
    ),
    'meta_query' => array(
      array(
        'key' => 'wooms_session_id',
        'value' => $session,
        'compare' => '!=',
      ),
      array(
        'key' => 'wooms_id',
        'compare' => 'EXISTS',
      ),
    ),

  );

  return get_posts($args);
}

/**
 * проверяем надо ли скрывать продукты
 */
function is_disable()
{
  return true;
}


function display_state()
{

  $strings = [];

  $strings[] = 'Скрытие товаров по метке импорта отключено. Старые задания не изменяют товары.';

  $strings[] = sprintf('Очередь задач: <a href="%s">открыть</a>', admin_url('admin.php?page=wc-status&tab=action-scheduler&s=wooms_schedule_clear_old_products_walker&orderby=schedule&order=desc'));

  $strings[] = sprintf( 'Журнал обработки: <a href="%s">открыть</a>', admin_url( 'admin.php?page=wc-status&tab=logs&source=WooMS-ProductsHider' ) );

  echo '<h2>Скрытие продуктов</h2>';
  foreach ($strings as $string) {
    printf('<p>%s</p>', $string);
  }
}
