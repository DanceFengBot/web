<?php

/**
 * 舞小枫 · 舞立方助手 —— 扩展数据接口
 *
 * 包含三部分：
 *   1. 登录：微信扫码（获取二维码 + 轮询）与手机号（图形码 + 短信码）；
 *   2. 查询：按地区查找机台（高德地理编码 + 舞立方机台接口）；
 *   3. 兑换：批量兑换自制谱兑换码；
 *   4. 帮助：功能说明（纯本地静态数据，不再依赖后端）。
 *
 * @package dancefengbot
 */

if(!defined('DFB_STANDALONE')) {
	exit('Access Denied');
}

/* ======================================================================
 * 一、微信扫码登录
 * ==================================================================== */

/**
 * 生成登录二维码。
 *
 * 不传 ``id`` 调用 ``GetQrCode``：服务端会自动新建二维码会话，
 * 返回的 ``ID`` 就是后续 ``/Dance/token`` 使用的 ``client_id``，
 * 因此不再需要预配置客户端 ID。
 *
 * @param string $account 当前账号标识（服务端注入）
 * @return array
 * @throws DfbError
 */
function dfb_login_qr_start($account) {
	$resp = dfb_http_json('GET', DFB_CUBE_BASE.'/api/Common/GetQrCode', array(), null, 20);
	if($resp['status'] === 0) {
		throw new DfbError(dfb_http_fail_message($resp), 502);
	}
	if($resp['status'] !== 200) {
		throw new DfbError('二维码获取失败（HTTP '.intval($resp['status']).'），请稍后再试', 502);
	}
	$data = is_array($resp['data']) ? $resp['data'] : array();
	$url = isset($data['QrcodeUrl']) ? trim((string)$data['QrcodeUrl']) : '';
	$clientId = isset($data['ID']) ? trim((string)$data['ID']) : '';
	if($url === '' || $clientId === '') {
		throw new DfbError('二维码响应解析失败，请稍后再试', 502);
	}

	$image = dfb_http('GET', $url, array(), null, 20);
	if($image['status'] === 0) {
		throw new DfbError(dfb_http_fail_message($image), 502);
	}
	if($image['status'] !== 200 || $image['body'] === '') {
		throw new DfbError('二维码图片下载失败，请稍后再试', 502);
	}

	/* 同一账号重新获取二维码时，先清掉上一次未完成的会话，避免旧票据长期占位 */
	dfb_session_clear_account($account);

	$ticket = dfb_new_ticket();
	dfb_session_set($ticket, array(
		'type'     => 'qrcode',
		'clientId' => $clientId,
		'account'  => $account,
		'created'  => time(),
	));

	return array(
		'ok'     => true,
		'ticket' => $ticket,
		'qr'     => dfb_image_data_url($image['body']),
		'tip'    => '🤗 快用微信扫码，在五分钟内登录上吧~',
	);
}

/**
 * 轮询扫码结果（每次请求只查一次，不阻塞）。
 *
 * @param string $ticket
 * @param string $account
 * @return array
 * @throws DfbError
 */
function dfb_login_qr_poll($ticket, $account) {
	$session = dfb_session_get($ticket);
	if(!$session || !isset($session['type']) || $session['type'] !== 'qrcode') {
		throw new DfbError('登录票据已失效，请重新获取二维码。', 404);
	}
	if(!isset($session['account']) || $session['account'] !== $account) {
		throw new DfbError('登录票据与当前账号不匹配，请重新获取二维码。', 403);
	}
	if(time() - intval($session['created']) > 300) {
		dfb_session_delete($ticket);
		return array('ok' => false, 'status' => 'timeout', 'message' => '超时啦~ 请重试一下吧！');
	}

	$resp = dfb_http_json(
		'POST',
		DFB_CUBE_BASE.'/token',
		array('Content-Type: application/x-www-form-urlencoded'),
		array(
			'client_type' => 'qrcode',
			'grant_type'  => 'client_credentials',
			'client_id'   => $session['clientId'],
		),
		15
	);
	if($resp['status'] !== 200 || !is_array($resp['data']) || empty($resp['data']['access_token'])) {
		return array('ok' => true, 'status' => 'waiting', 'message' => '等待扫码中…');
	}

	$token = array(
		'userId'       => isset($resp['data']['userId']) ? intval($resp['data']['userId']) : 0,
		'accessToken'  => (string)$resp['data']['access_token'],
		'refreshToken' => isset($resp['data']['refresh_token']) ? (string)$resp['data']['refresh_token'] : '',
		'recTime'      => dfb_now_ms(),
		'available'    => 1,
	);
	dfb_token_set($account, $token);
	dfb_session_delete($ticket);

	return array(
		'ok'      => true,
		'status'  => 'success',
		'userId'  => $token['userId'],
		'message' => '登录成功啦~(●\'◡\'●) 你的ID是：'.$token['userId'],
	);
}

/* ======================================================================
 * 二、手机号登录
 * ==================================================================== */

/**
 * 校验手机号登录会话。
 *
 * @param string $ticket
 * @param string $account
 * @return array
 * @throws DfbError
 */
function dfb_phone_session($ticket, $account) {
	$session = dfb_session_get($ticket);
	if(!$session || !isset($session['type']) || $session['type'] !== 'phone') {
		throw new DfbError('登录票据已失效，请重新获取图形验证码。', 404);
	}
	if(!isset($session['account']) || $session['account'] !== $account) {
		throw new DfbError('登录票据与当前账号不匹配，请重新获取图形验证码。', 403);
	}
	if(time() - intval($session['created']) > 900) {
		dfb_session_delete($ticket);
		throw new DfbError('登录票据已超时，请重新获取图形验证码。', 400);
	}
	return $session;
}

/**
 * 第一步：获取图形验证码。
 *
 * @param string $account
 * @param string $phone
 * @return array
 * @throws DfbError
 */
function dfb_login_phone_start($account, $phone) {
	$phone = trim((string)$phone);
	if($phone === '') {
		throw new DfbError('请填写手机号', 400);
	}
	if(!preg_match('/^1\d{6,14}$/', $phone)) {
		throw new DfbError('手机号格式看起来不太对，请检查后重试。', 400);
	}

	$resp = dfb_http('GET', DFB_CUBE_BASE.'/api/Common/GetGraphCode?phone='.rawurlencode($phone), array(), null, 20);
	if($resp['status'] === 0) {
		throw new DfbError(dfb_http_fail_message($resp), 502);
	}

	$body = trim((string)$resp['body']);
	if($resp['status'] !== 200) {
		/* 上游错误形如 {"Message":"不合法的手机号"}，优先回显它自己的说法 */
		throw new DfbError(
			dfb_upstream_message($resp, '图形验证码获取失败（HTTP '.intval($resp['status']).'），请稍后再试。'),
			400
		);
	}

	/* 上游返回的是一段被双引号包住的 base64 文本；也兼容直接返回 data URL 的情况 */
	$raw = trim($body, " \t\n\r\0\x0B\"'");
	if(stripos($raw, 'data:') === 0) {
		$comma = strpos($raw, ',');
		$raw = $comma === false ? '' : substr($raw, $comma + 1);
	}
	$raw = preg_replace('/\s+/', '', $raw);
	if($raw === '' || !preg_match('#^[A-Za-z0-9+/=]+$#', $raw)) {
		throw new DfbError('图形验证码响应格式异常，请稍后再试。', 502);
	}
	$image = base64_decode($raw, true);
	if(!is_string($image) || strlen($image) < 32) {
		throw new DfbError('图形验证码解析失败，请稍后再试。', 502);
	}

	dfb_session_clear_account($account);

	$ticket = dfb_new_ticket();
	dfb_session_set($ticket, array(
		'type'    => 'phone',
		'phone'   => $phone,
		'account' => $account,
		'created' => time(),
	));

	return array(
		'ok'     => true,
		'ticket' => $ticket,
		'phone'  => $phone,
		/* 舞立方返回的实际是 GIF，这里按文件头自动判断，避免 MIME 写死成 png 后浏览器不渲染 */
		'graph'  => dfb_image_data_url($image),
		'mime'   => dfb_image_mime($image),
		'tip'    => '🐈 reCATcha 猫娘检测！请填写图片中的识别码',
	);
}

/**
 * 第二步：校验图形验证码并下发短信。
 *
 * @param string $ticket
 * @param string $account
 * @param string $graphCode
 * @return array
 * @throws DfbError
 */
function dfb_login_phone_sms($ticket, $account, $graphCode) {
	$graphCode = trim((string)$graphCode);
	if($graphCode === '') {
		throw new DfbError('请填写图形验证码', 400);
	}
	$session = dfb_phone_session($ticket, $account);

	$resp = dfb_http(
		'GET',
		DFB_CUBE_BASE.'/api/Common/GetSMSCode?phone='.rawurlencode($session['phone']).'&graphCode='.rawurlencode($graphCode),
		array(),
		null,
		20
	);
	if($resp['status'] === 0) {
		throw new DfbError(dfb_http_fail_message($resp), 502);
	}
	if($resp['status'] !== 200) {
		/* 优先回显上游自己的说法（形如 {"Message":"验证码错误"}） */
		throw new DfbError(dfb_upstream_message($resp, '图形验证码错误，请重新输入'), 400);
	}
	return array('ok' => true, 'message' => '很棒，你不是一只猫娘！验证码已发出，请及时查收', 'phone' => $session['phone']);
}

/**
 * 第三步：短信验证码换 Token。
 *
 * @param string $ticket
 * @param string $account
 * @param string $smsCode
 * @return array
 * @throws DfbError
 */
function dfb_login_phone_verify($ticket, $account, $smsCode) {
	$smsCode = trim((string)$smsCode);
	if($smsCode === '') {
		throw new DfbError('请填写短信验证码', 400);
	}
	$session = dfb_phone_session($ticket, $account);

	$resp = dfb_http_json(
		'POST',
		DFB_CUBE_BASE.'/token',
		array('Content-Type: application/x-www-form-urlencoded'),
		array(
			'client_type'   => 'phone',
			'grant_type'    => 'client_credentials',
			'client_id'     => $session['phone'],
			'client_secret' => $smsCode,
		),
		20
	);
	if($resp['status'] === 0) {
		throw new DfbError(dfb_http_fail_message($resp), 502);
	}
	if($resp['status'] !== 200 || !is_array($resp['data']) || empty($resp['data']['access_token'])) {
		throw new DfbError(dfb_upstream_message($resp, '验证码错误，请重新输入'), 400);
	}

	$token = array(
		'userId'       => isset($resp['data']['userId']) ? intval($resp['data']['userId']) : 0,
		'accessToken'  => (string)$resp['data']['access_token'],
		'refreshToken' => isset($resp['data']['refresh_token']) ? (string)$resp['data']['refresh_token'] : '',
		'recTime'      => dfb_now_ms(),
		'available'    => 1,
	);
	dfb_token_set($account, $token);
	dfb_session_delete($ticket);

	return array(
		'ok'      => true,
		'userId'  => $token['userId'],
		'message' => '登录成功啦~(●\'◡\'●) 你的ID是：'.$token['userId'],
	);
}

/* ======================================================================
 * 三、机台查询
 * ==================================================================== */

/**
 * 读取高德地图 Web 服务 Key（缺失时抛出可读错误）。
 *
 * @return string
 * @throws DfbError
 */
function dfb_gaode_key() {
	$config = dfb_config();
	$key = trim((string)$config['dfb_gaode_key']);
	if($key === '' || $key === 'xxx') {
		throw new DfbError('还没有配置「高德地图 Key」，请在 config.php 里填写 dfb_gaode_key（查找 / 添加机台需要）。', 500);
	}
	return $key;
}

/**
 * 高德返回值可能是字符串、空数组或 null，这里统一成字符串。
 *
 * @param mixed $value
 * @return string
 */
function dfb_gaode_text($value) {
	return is_scalar($value) ? trim((string)$value) : '';
}

/**
 * 区县列表缓存文件（按城市缓存 7 天，减少高德配额消耗）。
 *
 * @return string
 */
function dfb_gaode_district_cache_path() {
	return dfb_data_dir().'gaode_districts.php';
}

/**
 * 读取区县缓存。
 *
 * @return array
 */
function dfb_gaode_district_cache_read() {
	$raw = @file_get_contents(dfb_gaode_district_cache_path());
	if(!is_string($raw) || $raw === '') {
		return array();
	}
	$pos = strpos($raw, '{');
	if($pos === false) {
		return array();
	}
	$data = json_decode(substr($raw, $pos), true);
	if(!is_array($data)) {
		return array();
	}
	return isset($data['entries']) && is_array($data['entries']) ? $data['entries'] : array();
}

/**
 * 写入区县缓存（顺手清掉过期项）。
 *
 * @param array $entries
 * @return void
 */
function dfb_gaode_district_cache_write($entries) {
	$now = time();
	foreach($entries as $key => $item) {
		if(!is_array($item) || empty($item['updated']) || intval($item['updated']) + 7 * 86400 <= $now) {
			unset($entries[$key]);
		}
	}
	$content = "<?php exit; ?>\n".dfb_json_pretty(array('entries' => $entries));
	@file_put_contents(dfb_gaode_district_cache_path(), $content, LOCK_EX);
}

/**
 * 查询某个城市下的区县列表。
 *
 * @param string $city 城市名（直辖市可直接传省名）
 * @return array
 */
function dfb_gaode_districts($city) {
	$city = trim((string)$city);
	if($city === '') {
		return array();
	}
	$cache = dfb_gaode_district_cache_read();
	if(isset($cache[$city]['list']) && is_array($cache[$city]['list'])
		&& intval($cache[$city]['updated']) + 7 * 86400 > time()) {
		return $cache[$city]['list'];
	}
	$key = dfb_gaode_key();
	$resp = dfb_http_json(
		'GET',
		'https://restapi.amap.com/v3/config/district?keywords='.rawurlencode($city)
			.'&subdistrict=1&extensions=base&key='.rawurlencode($key),
		array(),
		null,
		20
	);
	if($resp['status'] !== 200 || !is_array($resp['data']) || (isset($resp['data']['status']) && (string)$resp['data']['status'] !== '1')) {
		return array();
	}
	$list = array();
	$root = isset($resp['data']['districts'][0]) && is_array($resp['data']['districts'][0])
		? $resp['data']['districts'][0]
		: array();
	if(isset($root['districts']) && is_array($root['districts'])) {
		foreach($root['districts'] as $item) {
			$name = isset($item['name']) ? trim((string)$item['name']) : '';
			if($name !== '') {
				$list[] = $name;
			}
		}
	}
	$list = array_values(array_unique($list));
	if($list) {
		$cache[$city] = array('updated' => time(), 'list' => $list);
		dfb_gaode_district_cache_write($cache);
	}
	return $list;
}

/**
 * 省 / 市 / 区三级行政区划缓存文件（按关键词缓存 7 天）。
 *
 * @return string
 */
function dfb_gaode_division_cache_path() {
	return dfb_data_dir().'gaode_divisions.php';
}

/**
 * 读取三级行政区划缓存。
 *
 * @return array
 */
function dfb_gaode_division_cache_read() {
	$raw = @file_get_contents(dfb_gaode_division_cache_path());
	if(!is_string($raw) || $raw === '') {
		return array();
	}
	$pos = strpos($raw, '{');
	if($pos === false) {
		return array();
	}
	$data = json_decode(substr($raw, $pos), true);
	if(!is_array($data)) {
		return array();
	}
	return isset($data['entries']) && is_array($data['entries']) ? $data['entries'] : array();
}

/**
 * 写入三级行政区划缓存（顺手清掉过期项）。
 *
 * @param array $entries
 * @return void
 */
function dfb_gaode_division_cache_write($entries) {
	$now = time();
	foreach($entries as $key => $item) {
		if(!is_array($item) || empty($item['updated']) || intval($item['updated']) + 7 * 86400 <= $now) {
			unset($entries[$key]);
		}
	}
	$content = "<?php exit; ?>\n".dfb_json_pretty(array('entries' => $entries));
	@file_put_contents(dfb_gaode_division_cache_path(), $content, LOCK_EX);
}

/**
 * 查询高德行政区划的下级列表（省 / 市 / 区通用）。
 *
 * keyword 为空表示查询全国省份（keywords=中国）。
 *
 * @param string $keyword
 * @return array 每项 array('name', 'level', 'adcode')
 */
function dfb_gaode_division_items($keyword) {
	$keyword = trim((string)$keyword);
	if($keyword === '') {
		$keyword = '中国';
	}
	$cache = dfb_gaode_division_cache_read();
	if(isset($cache[$keyword]['items']) && is_array($cache[$keyword]['items'])
		&& intval($cache[$keyword]['updated']) + 7 * 86400 > time()) {
		return $cache[$keyword]['items'];
	}
	$key = dfb_gaode_key();
	$resp = dfb_http_json(
		'GET',
		'https://restapi.amap.com/v3/config/district?keywords='.rawurlencode($keyword)
			.'&subdistrict=1&extensions=base&key='.rawurlencode($key),
		array(),
		null,
		20
	);
	if($resp['status'] !== 200 || !is_array($resp['data']) || (isset($resp['data']['status']) && (string)$resp['data']['status'] !== '1')) {
		return array();
	}
	$root = isset($resp['data']['districts'][0]) && is_array($resp['data']['districts'][0])
		? $resp['data']['districts'][0]
		: array();
	$items = array();
	if(isset($root['districts']) && is_array($root['districts'])) {
		foreach($root['districts'] as $item) {
			$name = isset($item['name']) ? trim((string)$item['name']) : '';
			if($name === '') {
				continue;
			}
			$items[] = array(
				'name'   => $name,
				'level'  => isset($item['level']) ? trim((string)$item['level']) : '',
				'adcode' => isset($item['adcode']) ? trim((string)$item['adcode']) : '',
			);
		}
	}
	if($items) {
		$cache[$keyword] = array('updated' => time(), 'items' => $items);
		dfb_gaode_division_cache_write($cache);
	}
	return $items;
}

/**
 * 是否直辖市（北京 / 上海 / 天津 / 重庆）。
 *
 * @param string $province
 * @return bool
 */
function dfb_machine_is_municipality($province) {
	return in_array(trim((string)$province), array('北京市', '上海市', '天津市', '重庆市'), true);
}

/**
 * 直辖市下辖的区县列表。
 *
 * 高德行政区划里直辖市是「省 → 北京城区 / 上海城区（city）→ 区县」，
 * 所以只查省级得到的是「北京城区」而不是区县，需要再按 city 的 adcode
 * 查下一级；若接口直接返回了 district 级子项则直接使用。
 *
 * @param array $provinceItems dfb_gaode_division_items($province) 的结果
 * @return array 区县名称
 */
function dfb_machine_municipality_districts($provinceItems) {
	$out = array();
	foreach($provinceItems as $item) {
		$level = isset($item['level']) ? $item['level'] : '';
		$adcode = isset($item['adcode']) ? $item['adcode'] : '';
		if($level !== 'city' || $adcode === '') {
			continue;
		}
		foreach(dfb_gaode_division_items($adcode) as $child) {
			if(isset($child['name']) && $child['name'] !== '') {
				$out[] = $child['name'];
			}
		}
	}
	if(!$out) {
		foreach($provinceItems as $item) {
			if($item['level'] === 'district' && $item['name'] !== '') {
				$out[] = $item['name'];
			}
		}
	}
	return array_values(array_unique($out));
}

/**
 * 省份排序：直辖市置顶，台港澳置底，其余按常见行政区顺序。
 *
 * @param array $provinces
 * @return array
 */
function dfb_machine_sort_provinces($provinces) {
	static $order = array(
		'北京市', '天津市', '上海市', '重庆市',
		'河北省', '山西省', '内蒙古自治区', '辽宁省', '吉林省', '黑龙江省',
		'江苏省', '浙江省', '安徽省', '福建省', '江西省', '山东省',
		'河南省', '湖北省', '湖南省',
		'广东省', '广西壮族自治区', '海南省',
		'四川省', '贵州省', '云南省', '西藏自治区',
		'陕西省', '甘肃省', '青海省', '宁夏回族自治区', '新疆维吾尔自治区',
		'台湾省', '香港特别行政区', '澳门特别行政区',
	);
	static $rank = null;
	if($rank === null) {
		$rank = array();
		foreach($order as $index => $name) {
			$rank[$name] = $index;
		}
	}
	$items = array();
	$position = 0;
	foreach($provinces as $name) {
		$items[] = array(
			'name'     => $name,
			'rank'     => isset($rank[$name]) ? $rank[$name] : 1000,
			'position' => $position++,
		);
	}
	usort($items, function ($a, $b) {
		if($a['rank'] === $b['rank']) {
			return $a['position'] < $b['position'] ? -1 : 1;
		}
		return $a['rank'] < $b['rank'] ? -1 : 1;
	});
	$out = array();
	foreach($items as $item) {
		$out[] = $item['name'];
	}
	return $out;
}

/**
 * 省 / 市 / 区三级选择框数据。
 *
 * - 不传 province：返回省份列表；
 * - 只传 province：返回城市列表；直辖市直接返回「市辖区」+ 区县列表；
 * - 传 province + city：返回区县列表。
 *
 * @param array $input
 * @return array
 * @throws DfbError
 */
function dfb_machine_regions_lookup($input) {
	$province = isset($input['province']) ? trim((string)$input['province']) : '';
	$city = isset($input['city']) ? trim((string)$input['city']) : '';

	if($province === '') {
		$items = dfb_gaode_division_items('中国');
		$provinces = array();
		foreach($items as $item) {
			if($item['name'] !== '') {
				$provinces[] = $item['name'];
			}
		}
		if(!$provinces) {
			throw new DfbError('高德地图行政区划获取失败，请稍后再试。', 502);
		}
		return array('ok' => true, 'level' => 'province', 'provinces' => dfb_machine_sort_provinces($provinces));
	}

	/* 先确认这个省的下级是「市」还是「区县」：直辖市没有市级 */
	$provinceItems = dfb_gaode_division_items($province);
	$cities = array();
	$districts = array();
	foreach($provinceItems as $item) {
		if($item['level'] === 'city') {
			$cities[] = $item['name'];
		} else {
			$districts[] = $item['name'];
		}
	}
	$isMunicipality = dfb_machine_is_municipality($province) || !$cities;

	if($city === '') {
		if($isMunicipality) {
			$districtNames = $districts;
			if(!$districtNames) {
				$districtNames = dfb_machine_municipality_districts($provinceItems);
			}
			if(!$districtNames) {
				throw new DfbError('没有取到该直辖市的区县列表，请稍后再试。', 502);
			}
			return array(
				'ok'           => true,
				'level'        => 'district',
				'municipality' => true,
				'city'         => '市辖区',
				'cityValue'    => '市辖区',
				'districts'    => $districtNames,
			);
		}
		if(!$cities) {
			throw new DfbError('没有取到该省份的城市列表，请稍后再试。', 502);
		}
		return array('ok' => true, 'level' => 'city', 'municipality' => false, 'cities' => $cities);
	}

	if($isMunicipality) {
		$districtNames = dfb_machine_municipality_districts($provinceItems);
		if(!$districtNames) {
			$districtNames = $districts;
		}
		if(!$districtNames) {
			throw new DfbError('没有取到该直辖市的区县列表，请稍后再试。', 502);
		}
		return array(
			'ok'           => true,
			'level'        => 'district',
			'municipality' => true,
			'city'         => '市辖区',
			'districts'    => $districtNames,
		);
	}

	/* 区县列表：普通省份按城市名查询 */
	$items = dfb_gaode_division_items($city);
	$districts = array();
	foreach($items as $item) {
		if($item['name'] !== '') {
			$districts[] = $item['name'];
		}
	}
	if(!$districts) {
		throw new DfbError('没有取到该城市的区县列表，请稍后再试。', 502);
	}
	return array(
		'ok'           => true,
		'level'        => 'district',
		'municipality' => false,
		'city'         => $city,
		'districts'    => $districts,
	);
}

/**
 * 地图选点用：地址 → 坐标，或坐标 → 省市区 + 区县列表。
 *
 * @param array $input address 或 location（"lng,lat"）
 * @return array
 * @throws DfbError
 */
function dfb_machine_geo_lookup($input) {
	$key = dfb_gaode_key();
	$address = isset($input['address']) ? trim((string)$input['address']) : '';
	$location = isset($input['location']) ? trim((string)$input['location']) : '';
	if($location === '' && $address === '') {
		throw new DfbError('请提供地址或地图坐标。', 400);
	}

	$province = '';
	$city = '';
	$district = '';
	$adcode = '';
	$formatted = '';

	if($location !== '') {
		if(!preg_match('/^-?\d+(\.\d+)?,-?\d+(\.\d+)?$/', $location)) {
			throw new DfbError('地图坐标格式不正确。', 400);
		}
		$parts = explode(',', $location);
		$lng = floatval($parts[0]);
		$lat = floatval($parts[1]);
		if($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) {
			throw new DfbError('地图坐标超出范围。', 400);
		}
		$resp = dfb_http_json(
			'GET',
			'https://restapi.amap.com/v3/geocode/regeo?location='.rawurlencode($location)
				.'&extensions=base&key='.rawurlencode($key),
			array(),
			null,
			20
		);
		if($resp['status'] !== 200 || !is_array($resp['data']) || (isset($resp['data']['status']) && (string)$resp['data']['status'] !== '1')) {
			throw new DfbError('高德地图逆地理编码失败，请稍后再试。', 502);
		}
		$regeo = isset($resp['data']['regeocode']) && is_array($resp['data']['regeocode'])
			? $resp['data']['regeocode']
			: array();
		$comp = isset($regeo['addressComponent']) && is_array($regeo['addressComponent'])
			? $regeo['addressComponent']
			: array();
		$province = dfb_gaode_text(isset($comp['province']) ? $comp['province'] : '');
		$city = dfb_gaode_text(isset($comp['city']) ? $comp['city'] : '');
		$district = dfb_gaode_text(isset($comp['district']) ? $comp['district'] : '');
		$adcode = dfb_gaode_text(isset($comp['adcode']) ? $comp['adcode'] : '');
		$formatted = dfb_gaode_text(isset($regeo['formatted_address']) ? $regeo['formatted_address'] : '');
	} else {
		$resp = dfb_http_json(
			'GET',
			'https://restapi.amap.com/v3/geocode/geo?address='.rawurlencode($address)
				.'&output=json&key='.rawurlencode($key),
			array(),
			null,
			20
		);
		if($resp['status'] !== 200 || !is_array($resp['data']) || (isset($resp['data']['status']) && (string)$resp['data']['status'] !== '1')) {
			throw new DfbError('高德地图地址解析失败，请稍后再试。', 502);
		}
		$geo = isset($resp['data']['geocodes'][0]) && is_array($resp['data']['geocodes'][0])
			? $resp['data']['geocodes'][0]
			: array();
		$location = dfb_gaode_text(isset($geo['location']) ? $geo['location'] : '');
		if($location === '' || strpos($location, ',') === false) {
			throw new DfbError('没有找到这个地址，请换个关键词或直接在地图上点选。', 404);
		}
		$parts = explode(',', $location);
		$lng = floatval($parts[0]);
		$lat = floatval($parts[1]);
		$province = dfb_gaode_text(isset($geo['province']) ? $geo['province'] : '');
		$city = dfb_gaode_text(isset($geo['city']) ? $geo['city'] : '');
		$district = dfb_gaode_text(isset($geo['district']) ? $geo['district'] : '');
		$adcode = dfb_gaode_text(isset($geo['adcode']) ? $geo['adcode'] : '');
		$formatted = $address;
	}

	$isMunicipality = dfb_machine_is_municipality($province);
	if($isMunicipality && ($city === '' || $city === $province)) {
		$city = '市辖区';
	}
	if($isMunicipality) {
		/* 直辖市的区县在「北京城区」等 city 级下面，需要再查一层 */
		$districts = dfb_machine_municipality_districts(dfb_gaode_division_items($province));
	} else {
		$districtKeyword = $city !== '' ? $city : $province;
		$districts = $districtKeyword !== '' ? dfb_gaode_districts($districtKeyword) : array();
	}

	return array(
		'ok'         => true,
		'longitude'  => $lng,
		'latitude'   => $lat,
		'location'   => $lng.','.$lat,
		'province'   => $province,
		'city'       => $city !== '' ? $city : $province,
		'district'   => $district,
		'adcode'     => $adcode,
		'address'    => $formatted,
		'districts'  => $districts,
	);
}

/**
 * 按地区查找舞立方机台。
 *
 * 上游接口结果之外，还会合并「用户投稿 + 管理员已通过」的本地机台。
 *
 * @param string $region
 * @param string $account
 * @return array
 * @throws DfbError
 */
function dfb_data_machine_list($region, $account = '') {
	$region = trim((string)$region);
	if($region === '') {
		throw new DfbError('格式：查找舞立方 (地区)', 400);
	}
	$len = function_exists('mb_strlen') ? mb_strlen($region, 'UTF-8') : strlen($region);
	if($len > 15) {
		throw new DfbError('地区名太长了（最多 15 个字）', 400);
	}

	$config = dfb_config();
	$key = trim((string)$config['dfb_gaode_key']);
	if($key === '' || $key === 'xxx') {
		throw new DfbError('还没有配置「高德地图 Key」，请在 config.php 里填写 dfb_gaode_key（只有「查找机台」需要）。', 500);
	}

	$geo = dfb_http_json(
		'GET',
		'https://restapi.amap.com/v3/geocode/geo?address='.rawurlencode($region).'&output=json&key='.rawurlencode($key),
		array(),
		null,
		20
	);
	if($geo['status'] !== 200 || !is_array($geo['data'])) {
		throw new DfbError('高德地图接口请求失败，请稍后再试。', 502);
	}
	if(isset($geo['data']['status']) && (string)$geo['data']['status'] === '0') {
		$info = isset($geo['data']['info']) ? dfb_truncate($geo['data']['info'], 60) : '未知错误';
		throw new DfbError('高德地图返回错误：'.$info.'（请检查 Key 是否有效、配额是否用尽）', 502);
	}
	$location = '';
	if(isset($geo['data']['geocodes'][0]['location'])) {
		$location = (string)$geo['data']['geocodes'][0]['location'];
	}
	if($location === '' || strpos($location, ',') === false) {
		throw new DfbError('在“'.$region.'”似乎没有找到舞立方欸...', 404);
	}
	$parts = explode(',', $location);
	$lng = trim($parts[0]);
	$lat = trim($parts[1]);

	$resp = dfb_http_json(
		'GET',
		DFB_CUBE_BASE.'/OAuth/GetMachineListByLocation?lng='.rawurlencode($lng).'&lat='.rawurlencode($lat),
		array(),
		null,
		25
	);
	if($resp['status'] !== 200 || !is_array($resp['data'])) {
		throw new DfbError('机台列表获取失败，请稍后再试。', 502);
	}

	$list = array();
	$excluded = array();
	$online = 0;
	$exclusions = function_exists('dfb_machine_exclusions_read') ? dfb_machine_exclusions_read() : array();
	$token = $account !== '' && function_exists('dfb_token_get') ? dfb_token_get($account) : null;
	$currentUserId = is_array($token) && isset($token['userId']) ? intval($token['userId']) : 0;
	foreach($resp['data'] as $item) {
		if(!is_array($item)) {
			continue;
		}
		$isOnline = !empty($item['Online']);
		if($isOnline) {
			$online++;
		}
		$terminalId = isset($item['MachineTerminalID']) ? trim((string)$item['MachineTerminalID']) : '';
		$images = array();
		foreach(array('Img1', 'Img2') as $imageKey) {
			$path = isset($item[$imageKey]) ? trim((string)$item[$imageKey]) : '';
			if($path === '') {
				continue;
			}
			if(stripos($path, 'http://') === 0 || stripos($path, 'https://') === 0) {
				$images[] = $path;
			} else {
				$images[] = rtrim(DFB_CUBE_BASE, '/').'/'.ltrim($path, '/');
			}
		}
		$summary = $terminalId !== '' ? dfb_machine_reviews_summary($terminalId) : array('count' => 0, 'avg' => 0);
		$record = array(
			'terminalId'   => $terminalId,
			'placeName'    => isset($item['PlaceName']) ? (string)$item['PlaceName'] : '',
			'address'      => isset($item['Address']) ? (string)$item['Address'] : '',
			'provinceCity' => isset($item['ProvinceAndCity']) ? (string)$item['ProvinceAndCity'] : '',
			'online'       => $isOnline,
			'show'         => isset($item['MachineType']) && intval($item['MachineType']) === 1,
			'verified'     => isset($item['VerifiedState']) ? intval($item['VerifiedState']) : 0,
			'latitude'     => isset($item['Latitude']) ? (float)$item['Latitude'] : 0,
			'longitude'    => isset($item['Longitude']) ? (float)$item['Longitude'] : 0,
			'images'       => $images,
			'reviewCount'  => intval($summary['count']),
			'reviewAvg'    => floatval($summary['avg']),
		);
		$exclusion = ($terminalId !== '' && isset($exclusions[$terminalId])) ? $exclusions[$terminalId] : null;
		if($exclusion && $exclusion['status'] === 'approved') {
			if($isOnline && $online > 0) {
				$online--;
			}
			$record['exclusionReason'] = $exclusion['reason'];
			$record['exclusionBy'] = $exclusion['userName'];
			$record['exclusionAt'] = $exclusion['createdAt'];
			$excluded[] = $record;
			continue;
		}
		$record['exclusionStatus'] = $exclusion ? $exclusion['status'] : '';
		$record['exclusionReason'] = $exclusion ? $exclusion['reason'] : '';
		$record['exclusionMine'] = $exclusion && intval($exclusion['userId']) === $currentUserId;
		$list[] = $record;
	}
	/* 合并用户投稿、管理员已通过的本地机台 */
	if(function_exists('dfb_machine_submissions_approved')) {
		foreach(dfb_machine_submissions_approved() as $sub) {
			if(!dfb_machine_submission_matches_region($sub, $region, $lng, $lat)) {
				continue;
			}
			$terminalId = isset($sub['terminalId']) ? trim((string)$sub['terminalId']) : '';
			if($terminalId === '') {
				continue;
			}
			$summary = dfb_machine_reviews_summary($terminalId);
			$images = array();
			foreach(array('frontImage', 'machineImage') as $imageKey) {
				$url = isset($sub[$imageKey]) ? trim((string)$sub[$imageKey]) : '';
				if($url !== '') {
					$images[] = $url;
				}
			}
			$provinceCity = trim(dfb_gaode_text(isset($sub['province']) ? $sub['province'] : '').' '
				.trim((string)(isset($sub['city']) ? $sub['city'] : '')));
			$localAddress = isset($sub['address']) ? (string)$sub['address'] : '';
			$localDistrict = isset($sub['district']) ? (string)$sub['district'] : '';
			if($localDistrict !== '') {
				$hasDistrict = function_exists('mb_strpos')
					? mb_strpos($localAddress, $localDistrict, 0, 'UTF-8')
					: strpos($localAddress, $localDistrict);
				if($hasDistrict === false) {
					$localAddress = $localDistrict.' '.$localAddress;
				}
			}
			$record = array(
				'terminalId'   => $terminalId,
				'placeName'    => isset($sub['placeName']) ? (string)$sub['placeName'] : '',
				'address'      => trim($localAddress),
				'provinceCity' => $provinceCity,
				'online'       => false,
				'show'         => !empty($sub['show']),
				'verified'     => 1,
				'latitude'     => isset($sub['latitude']) ? (float)$sub['latitude'] : 0,
				'longitude'    => isset($sub['longitude']) ? (float)$sub['longitude'] : 0,
				'images'       => $images,
				'reviewCount'  => intval($summary['count']),
				'reviewAvg'    => floatval($summary['avg']),
				'local'        => true,
				'submittedBy'  => isset($sub['userName']) ? (string)$sub['userName'] : '',
			);
			$exclusion = isset($exclusions[$terminalId]) ? $exclusions[$terminalId] : null;
			if($exclusion && $exclusion['status'] === 'approved') {
				$record['exclusionReason'] = $exclusion['reason'];
				$record['exclusionBy'] = $exclusion['userName'];
				$record['exclusionAt'] = $exclusion['createdAt'];
				$excluded[] = $record;
				continue;
			}
			$record['exclusionStatus'] = $exclusion ? $exclusion['status'] : '';
			$record['exclusionReason'] = $exclusion ? $exclusion['reason'] : '';
			$record['exclusionMine'] = $exclusion && intval($exclusion['userId']) === $currentUserId;
			$list[] = $record;
		}
	}

	if(!$list && !$excluded) {
		throw new DfbError('在“'.$region.'”似乎没有找到舞立方欸...', 404);
	}

	/* 秀机置顶：官方机台与本地投稿统一按 show 排序，其余保持原有顺序 */
	if(count($list) > 1) {
		$ordered = array();
		foreach($list as $position => $item) {
			$ordered[] = array(
				'item'     => $item,
				'show'     => !empty($item['show']) ? 1 : 0,
				'position' => $position,
			);
		}
		usort($ordered, function ($a, $b) {
			if($a['show'] !== $b['show']) {
				return $a['show'] > $b['show'] ? -1 : 1;
			}
			return $a['position'] < $b['position'] ? -1 : 1;
		});
		$list = array();
		foreach($ordered as $row) {
			$list[] = $row['item'];
		}
	}

	return array(
		'ok'            => true,
		'region'        => $region,
		'total'         => count($list),
		'online'        => $online,
		'list'          => $list,
		'excluded'      => $excluded,
		'excludedTotal' => count($excluded),
	);
}

/* ======================================================================
 * 四、兑换码
 * ==================================================================== */

/**
 * 批量兑换自制谱兑换码（成功一个即停止，与 QQ 端行为一致）。
 *
 * @param array $token
 * @param array $codes
 * @return array
 * @throws DfbError
 */
function dfb_data_gain_codes($token, $codes) {
	$cleaned = array();
	if(is_array($codes)) {
		foreach($codes as $code) {
			$text = trim((string)$code);
			if($text !== '' && strlen($text) === 15 && preg_match('/^[A-Za-z0-9]{15}$/', $text)) {
				$cleaned[] = $text;
			}
		}
	}
	if(!$cleaned) {
		throw new DfbError('没有识别到有效的 15 位兑换码', 400);
	}
	$cleaned = array_slice($cleaned, 0, 24);

	$results = array();
	foreach($cleaned as $code) {
		$resp = dfb_http(
			'POST',
			DFB_CUBE_BASE.'/api/MusicData/GainMusicByCode?code='.rawurlencode($code),
			dfb_auth_headers($token),
			'',
			25
		);
		if($resp['status'] === 0) {
			$results[] = array('code' => $code, 'status' => '网络异常', 'ok' => false);
			break;
		}
		$ok = $resp['status'] === 200;
		$results[] = array(
			'code'   => $code,
			'status' => $ok ? '兑换成功' : '失败（'.intval($resp['status']).'）',
			'ok'     => $ok,
		);
		if($ok) {
			break;
		}
	}

	$success = false;
	foreach($results as $row) {
		if($row['ok']) {
			$success = true;
			break;
		}
	}
	return array(
		'ok'      => true,
		'success' => $success,
		'results' => $results,
		'message' => $success ? '兑换成功啦！快去背包找找吧' : '好像都失效了💦💦 换几个试试吧！',
	);
}

/* ======================================================================
 * 五、功能说明（本地静态数据）
 * ==================================================================== */

/**
 * 功能说明数据（对应原后端的 ``/api/help``）。
 *
 * @return array
 */
function dfb_data_help() {
	return array(
		'ok'        => true,
		'version'   => DFB_VERSION,
		'manualUrl' => 'https://www.kdocs.cn/l/ccLRaUCuNMX0',
		'note'      => '网页版由浏览器 Cookie 自动分配身份，所有数据由站点直接向舞立方接口拉取并在页面上渲染，不再生成图片。',
		'groups'    => array(
			array(
				'group' => '账号',
				'items' => array(
					array('cmd' => '扫码登录', 'desc' => '获取微信二维码，扫码后自动绑定（对应 QQ 端「登录」）'),
					array('cmd' => '手机号登录', 'desc' => '手机号 + 图形验证码 + 短信验证码（对应「手机号登录」）'),
					array('cmd' => '退出登录', 'desc' => '删除本账号保存的凭证（对应「退出登录 / #logout」）'),
				),
			),
			array(
				'group' => '我的数据',
				'items' => array(
					array('cmd' => '个人信息', 'desc' => '战力 / 积分 / 天梯段位 / 金币等（对应「个人信息」）'),
					array('cmd' => '查看他人', 'desc' => '填写他人舞立方 ID（对应「看看你的 <ID>」）'),
					array('cmd' => '战力分析 B15 / R15', 'desc' => '榜单前 15 + 最近游玩 15 首（对应「战力分析」）'),
					array('cmd' => '战力分析 B30', 'desc' => '榜单战力前 30 首（对应「战力分析b30」）'),
					array('cmd' => '战力分析 AP30', 'desc' => '满分成绩前 30 首（对应「战力分析ap30」）'),
					array('cmd' => '分数列表', 'desc' => '按等级列出成绩，每页 30 首（对应「分数列表 <等级>」）'),
					array('cmd' => '数据统计', 'desc' => '胜率 / 游玩次数 / 通过歌曲（对应「myri」）'),
				),
			),
			array(
				'group' => '查询与兑换',
				'items' => array(
					array('cmd' => '查找机台', 'desc' => '按地区查找附近机台（对应「查找舞立方 (地区)」）'),
					array('cmd' => '兑换码', 'desc' => '批量兑换 15 位自制谱兑换码'),
				),
			),
			array(
				'group' => 'Token',
				'items' => array(
					array('cmd' => '查看 Token', 'desc' => '查看当前账号的访问令牌（对应「#token」）'),
					array('cmd' => '强制刷新', 'desc' => '用 refresh_token 换新（对应「#refresh」）'),
					array('cmd' => '默认 Token', 'desc' => '查看 / 设置账号标识为 0 的默认凭证（对应「#token0 / #setToken0」）'),
					array('cmd' => '存储管理', 'desc' => '保存 / 重新载入本地凭证（对应「#save / #load」）'),
					array('cmd' => '清理登录状态', 'desc' => '清理卡住的登录会话（对应「#clearLogin」）'),
				),
			),
		),
	);
}
