<?php
/**
 * Action Scheduler (shipped with WooCommerce) publishes no stubs here: the functions the backup
 * job uses, with their documented signatures.
 *
 * @package Pirkoo
 */

/**
 * Enqueues an action to run as soon as possible.
 *
 * @param string       $hook  The hook.
 * @param array<mixed> $args  Its arguments.
 * @param string       $group Its group.
 * @return int
 */
function as_enqueue_async_action( $hook, $args = array(), $group = '' ) {
	return 0;
}

/**
 * Schedules an action to run once.
 *
 * @param int          $timestamp When.
 * @param string       $hook      The hook.
 * @param array<mixed> $args      Its arguments.
 * @param string       $group     Its group.
 * @return int
 */
function as_schedule_single_action( $timestamp, $hook, $args = array(), $group = '' ) {
	return 0;
}
