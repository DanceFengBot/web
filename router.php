<?php

/**
 * 舞小枫 · 舞立方助手 —— PHP 内置服务器路由（可选，仅本地 / 内网使用）
 *
 * 用法：
 *   php -S 127.0.0.1:8080 -t . router.php
 *
 * 为什么需要它：
 *   `php -S` 不会读取 .htaccess / web.config，默认会把 data/state.php、
 *   data/admin.php、config.php 等敏感文件直接暴露出去（Apache / IIS 有
 *   data/.htaccess 与 data/web.config 兜底，内置服务器没有）。
 *   本文件在路由层按路径拦截，其余请求交还给内置服务器处理。
 *
 * 生产环境仍建议用 Apache / IIS / nginx，并在服务器层禁止访问
 * data/、include/、config.php、bootstrap.php。
 */

/**
 * 返回 404，不暴露文件是否存在。
 *
 * @return void
 */
function dfb_router_deny() {
	http_response_code(404);
	header('Content-Type: text/plain; charset=utf-8');
	echo 'Not Found';
	exit;
}

$dfb_uri = isset($_SERVER['REQUEST_URI']) ? (string)$_SERVER['REQUEST_URI'] : '/';
$dfb_path = parse_url($dfb_uri, PHP_URL_PATH);
if(!is_string($dfb_path) || $dfb_path === '') {
	$dfb_path = '/';
}
$dfb_path = rawurldecode($dfb_path);
$dfb_path = str_replace('\\', '/', $dfb_path);
if(strpos($dfb_path, "\0") !== false) {
	dfb_router_deny();
}

/* 归一化 ./ 与 ../，避免 /data/../config.php 之类的绕过 */
$dfb_segments = array();
foreach(explode('/', $dfb_path) as $dfb_segment) {
	if($dfb_segment === '' || $dfb_segment === '.') {
		continue;
	}
	if($dfb_segment === '..') {
		array_pop($dfb_segments);
		continue;
	}
	$dfb_segments[] = $dfb_segment;
}
$dfb_clean = '/'.implode('/', $dfb_segments);
$dfb_lower = strtolower($dfb_clean);

/* 敏感目录 / 文件：data 存登录凭证与后台密码，include 是服务端代码 */
$dfb_blocked = array(
	'/data',
	'/include',
	'/config.php',
	'/bootstrap.php',
	'/router.php',
);
foreach($dfb_blocked as $dfb_target) {
	if($dfb_lower === $dfb_target || strpos($dfb_lower, $dfb_target.'/') === 0) {
		dfb_router_deny();
	}
}

/* 点文件（.git / .env / .htaccess 等）一律不对外；.well-known 需要放行 */
$dfb_first = isset($dfb_segments[0]) ? $dfb_segments[0] : '';
foreach($dfb_segments as $dfb_index => $dfb_segment) {
	if(substr($dfb_segment, 0, 1) !== '.') {
		continue;
	}
	if($dfb_index === 0 && $dfb_first === '.well-known') {
		continue;
	}
	dfb_router_deny();
}

/* 其余请求（静态资源、*.php）交给内置服务器处理 */
return false;
