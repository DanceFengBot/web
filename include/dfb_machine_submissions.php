<?php

/**
 * 舞小枫 · 舞立方助手 —— 用户手动添加机台（投稿 / 管理员审核）
 *
 * 流程：
 *   1. 登录用户在地图上选点、填写店铺信息并上传门头图 / 机台图；
 *   2. 投稿进入 pending，只有管理员能看到；
 *   3. 管理员通过后状态变成 approved，并分配 terminalId（LOCAL + 哈希），
 *      该机台会合并进「查找机台」的结果里；
 *   4. 驳回时记录理由，投稿人可以在「我的投稿」里看到。
 *
 * @package dancefengbot
 */

if(!defined('DFB_STANDALONE')) {
	exit('Access Denied');
}

/* 单个用户同时待审核的投稿上限，避免刷屏 */
if(!defined('DFB_MACHINE_SUBMISSION_MAX_PENDING')) {
	define('DFB_MACHINE_SUBMISSION_MAX_PENDING', 5);
}
/* 投稿总数上限 */
if(!defined('DFB_MACHINE_SUBMISSION_MAX_TOTAL')) {
	define('DFB_MACHINE_SUBMISSION_MAX_TOTAL', 5000);
}

/**
 * 投稿数据文件。
 *
 * @return string
 */
function dfb_machine_submissions_path() {
	return dfb_data_dir().'machine_submissions.php';
}

/**
 * 投稿图片目录（公开静态图片，只写入 jpg）。
 *
 * @return string
 */
function dfb_machine_submission_images_dir() {
	$dir = DFB_ROOT_DIR.'assets/machine_submissions/';
	if(!is_dir($dir)) {
		@mkdir($dir, 0755, true);
	}
	return $dir;
}

/**
 * 保存投稿图片（复用评价图片的压缩逻辑）。
 *
 * @param string $dataURL
 * @return string 图片绝对地址
 * @throws DfbError
 */
function dfb_machine_submission_save_image($dataURL) {
	return dfb_machine_review_save_image(
		$dataURL,
		dfb_machine_submission_images_dir(),
		'venue_',
		'assets/machine_submissions/'
	);
}

/**
 * 多字节安全长度。
 *
 * @param string $text
 * @return int
 */
function dfb_machine_submission_len($text) {
	return function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : strlen($text);
}

/**
 * 校验并规范单条投稿记录，非法记录返回 null。
 *
 * @param array $item
 * @return array|null
 */
function dfb_machine_submission_normalize($item) {
	if(!is_array($item)) {
		return null;
	}
	$id = isset($item['id']) ? trim((string)$item['id']) : '';
	if($id === '' || !preg_match('/^sub_[a-f0-9]{8,32}$/', $id)) {
		return null;
	}
	$status = isset($item['status']) ? (string)$item['status'] : 'pending';
	if($status !== 'pending' && $status !== 'approved' && $status !== 'rejected') {
		$status = 'pending';
	}
	$terminalId = isset($item['terminalId']) ? trim((string)$item['terminalId']) : '';
	if($terminalId !== '' && !preg_match('/^[A-Za-z0-9_-]{1,80}$/', $terminalId)) {
		$terminalId = '';
	}
	return array(
		'id'           => $id,
		'status'       => $status,
		'terminalId'   => $terminalId,
		'placeName'    => dfb_utf8_clean(isset($item['placeName']) ? (string)$item['placeName'] : ''),
		'province'     => dfb_utf8_clean(isset($item['province']) ? (string)$item['province'] : ''),
		'city'         => dfb_utf8_clean(isset($item['city']) ? (string)$item['city'] : ''),
		'district'     => dfb_utf8_clean(isset($item['district']) ? (string)$item['district'] : ''),
		'address'      => dfb_utf8_clean(isset($item['address']) ? (string)$item['address'] : ''),
		'latitude'     => isset($item['latitude']) ? round(floatval($item['latitude']), 6) : 0,
		'longitude'    => isset($item['longitude']) ? round(floatval($item['longitude']), 6) : 0,
		'frontImage'   => isset($item['frontImage']) ? trim((string)$item['frontImage']) : '',
		'machineImage' => isset($item['machineImage']) ? trim((string)$item['machineImage']) : '',
		'show'         => !empty($item['show']),
		'userId'       => isset($item['userId']) ? intval($item['userId']) : 0,
		'userName'     => dfb_utf8_clean(isset($item['userName']) ? (string)$item['userName'] : ''),
		'createdAt'    => isset($item['createdAt']) ? intval($item['createdAt']) : 0,
		'reviewedBy'   => dfb_utf8_clean(isset($item['reviewedBy']) ? (string)$item['reviewedBy'] : ''),
		'reviewedAt'   => isset($item['reviewedAt']) ? intval($item['reviewedAt']) : 0,
		'reason'       => dfb_utf8_clean(isset($item['reason']) ? (string)$item['reason'] : ''),
	);
}

/**
 * 读取全部投稿。
 *
 * @return array id => 记录
 */
function dfb_machine_submissions_read() {
	$raw = @file_get_contents(dfb_machine_submissions_path());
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
	$items = isset($data['entries']) && is_array($data['entries']) ? $data['entries'] : $data;
	$out = array();
	foreach($items as $item) {
		$entry = dfb_machine_submission_normalize($item);
		if($entry) {
			$out[$entry['id']] = $entry;
		}
	}
	return $out;
}

/**
 * 写入全部投稿（原子替换）。
 *
 * @param array $entries
 * @return bool
 */
function dfb_machine_submissions_write($entries) {
	$dir = dfb_data_dir();
	if(!dfb_dir_writable($dir)) {
		return false;
	}
	$clean = array();
	foreach($entries as $item) {
		$entry = dfb_machine_submission_normalize($item);
		if($entry) {
			$clean[$entry['id']] = $entry;
		}
	}
	$content = "<?php exit; ?>\n".dfb_json_pretty(array('entries' => $clean));
	$path = dfb_machine_submissions_path();
	$tmp = $path.'.'.substr(md5(uniqid('', true)), 0, 8).'.tmp';
	if(@file_put_contents($tmp, $content, LOCK_EX) === false) {
		return false;
	}
	if(!@rename($tmp, $path)) {
		@unlink($path);
		if(!@rename($tmp, $path)) {
			@unlink($tmp);
			return false;
		}
	}
	return true;
}

/**
 * 校验上传后的图片地址是否属于本站投稿图片目录。
 *
 * @param string $url
 * @return string 合法地址，非法返回空串
 */
function dfb_machine_submission_check_image($url) {
	$url = trim((string)$url);
	if($url === '' || strlen($url) > 600) {
		return '';
	}
	if(strpos($url, 'assets/machine_submissions/') === false) {
		return '';
	}
	if(!preg_match('#^https?://#i', $url)) {
		return '';
	}
	return $url;
}

/**
 * 提交一份机台投稿。
 *
 * @param array $token
 * @param array $input
 * @return array
 * @throws DfbError
 */
function dfb_machine_submission_add($token, $input) {
	$userId = isset($token['userId']) ? intval($token['userId']) : 0;
	if($userId <= 0) {
		throw new DfbError('请先登录再添加机台。', 401);
	}
	$placeName = dfb_utf8_clean(trim(isset($input['placeName']) ? (string)$input['placeName'] : ''));
	$district = dfb_utf8_clean(trim(isset($input['district']) ? (string)$input['district'] : ''));
	$address = dfb_utf8_clean(trim(isset($input['address']) ? (string)$input['address'] : ''));
	if($placeName === '' || dfb_machine_submission_len($placeName) > 40) {
		throw new DfbError('店铺名称不能为空，且最多 40 个字符。', 400);
	}
	if($district === '' || dfb_machine_submission_len($district) > 30) {
		throw new DfbError('请选择 / 填写所在区县（最多 30 个字符）。', 400);
	}
	if($address === '' || dfb_machine_submission_len($address) > 120) {
		throw new DfbError('请填写详细位置（最多 120 个字符）。', 400);
	}
	$lat = isset($input['latitude']) ? floatval($input['latitude']) : 0;
	$lng = isset($input['longitude']) ? floatval($input['longitude']) : 0;
	if($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) {
		throw new DfbError('经纬度不正确，请在地图上重新选点。', 400);
	}
	if(abs($lat) < 0.000001 && abs($lng) < 0.000001) {
		throw new DfbError('请先在地图上点选机台所在位置。', 400);
	}
	$frontImage = dfb_machine_submission_check_image(isset($input['frontImage']) ? $input['frontImage'] : '');
	$machineImage = dfb_machine_submission_check_image(isset($input['machineImage']) ? $input['machineImage'] : '');
	if($frontImage === '') {
		throw new DfbError('请上传店铺门头图。', 400);
	}
	if($machineImage === '') {
		throw new DfbError('请上传机台图。', 400);
	}
	$province = dfb_utf8_clean(trim(isset($input['province']) ? (string)$input['province'] : ''));
	$city = dfb_utf8_clean(trim(isset($input['city']) ? (string)$input['city'] : ''));
	if(dfb_machine_submission_len($province) > 30) {
		$province = '';
	}
	if(dfb_machine_submission_len($city) > 30) {
		$city = '';
	}

	$entries = dfb_machine_submissions_read();
	if(count($entries) >= DFB_MACHINE_SUBMISSION_MAX_TOTAL) {
		throw new DfbError('投稿数量已达上限，请稍后再试。', 503);
	}
	$pending = 0;
	foreach($entries as $entry) {
		if($entry['status'] === 'pending' && intval($entry['userId']) === $userId) {
			$pending++;
		}
	}
	if($pending >= DFB_MACHINE_SUBMISSION_MAX_PENDING) {
		throw new DfbError('你还有 '.$pending.' 份待审核的投稿，请等管理员处理后再提交。', 409);
	}

	do {
		$id = 'sub_'.dfb_random_hex(6);
	} while(isset($entries[$id]));

	$userName = dfb_utf8_clean(trim(isset($token['userName']) ? (string)$token['userName'] : ''));
	if($userName === '') {
		$userName = '舞立方用户 '.$userId;
	}
	$entries[$id] = array(
		'id'           => $id,
		'status'       => 'pending',
		'terminalId'   => '',
		'placeName'    => $placeName,
		'province'     => $province,
		'city'         => $city,
		'district'     => $district,
		'address'      => $address,
		'latitude'     => round($lat, 6),
		'longitude'    => round($lng, 6),
		'frontImage'   => $frontImage,
		'machineImage' => $machineImage,
		'show'         => !empty($input['show']),
		'userId'       => $userId,
		'userName'     => $userName,
		'createdAt'    => time(),
		'reviewedBy'   => '',
		'reviewedAt'   => 0,
		'reason'       => '',
	);
	if(!dfb_machine_submissions_write($entries)) {
		throw new DfbError('投稿保存失败，请稍后再试。', 500);
	}
	return $entries[$id];
}

/**
 * 管理员审核投稿。
 *
 * @param string $id
 * @param string $action approve / reject
 * @param string $reviewerName
 * @param string $reason
 * @return array
 * @throws DfbError
 */
function dfb_machine_submission_review($id, $action, $reviewerName, $reason = '') {
	$id = trim((string)$id);
	$action = (string)$action;
	if($action !== 'approve' && $action !== 'reject') {
		throw new DfbError('审核动作不正确。', 400);
	}
	$entries = dfb_machine_submissions_read();
	if($id === '' || !isset($entries[$id])) {
		throw new DfbError('投稿不存在或已被删除。', 404);
	}
	if($entries[$id]['status'] !== 'pending') {
		throw new DfbError('这份投稿已经审核过了。', 409);
	}
	$entry = $entries[$id];
	if($action === 'approve') {
		if($entry['terminalId'] === '') {
			$entry['terminalId'] = 'LOCAL'.strtoupper(substr(md5($entry['id']), 0, 10));
		}
		$entry['status'] = 'approved';
		$entry['reason'] = '';
	} else {
		$reason = dfb_utf8_clean(trim((string)$reason));
		if(dfb_machine_submission_len($reason) > 200) {
			$reason = dfb_truncate($reason, 200);
		}
		if($reason === '') {
			$reason = '未通过审核';
		}
		$entry['status'] = 'rejected';
		$entry['reason'] = $reason;
	}
	$entry['reviewedBy'] = dfb_utf8_clean(trim((string)$reviewerName));
	$entry['reviewedAt'] = time();
	$entries[$id] = $entry;
	if(!dfb_machine_submissions_write($entries)) {
		throw new DfbError('审核结果保存失败，请稍后再试。', 500);
	}
	return $entry;
}

/**
 * 待审核投稿（新投稿在前）。
 *
 * @return array
 */
function dfb_machine_submissions_pending() {
	$out = array();
	foreach(dfb_machine_submissions_read() as $entry) {
		if($entry['status'] === 'pending') {
			$out[] = $entry;
		}
	}
	usort($out, function ($a, $b) {
		return $a['createdAt'] > $b['createdAt'] ? -1 : 1;
	});
	return $out;
}

/**
 * 某个用户的全部投稿（新的在前）。
 *
 * @param int $userId
 * @return array
 */
function dfb_machine_submissions_mine($userId) {
	$userId = intval($userId);
	$out = array();
	foreach(dfb_machine_submissions_read() as $entry) {
		if($userId > 0 && intval($entry['userId']) === $userId) {
			$out[] = $entry;
		}
	}
	usort($out, function ($a, $b) {
		return $a['createdAt'] > $b['createdAt'] ? -1 : 1;
	});
	return $out;
}

/**
 * 已通过审核的投稿（即本地机台），审核时间新的在前。
 *
 * @return array
 */
function dfb_machine_submissions_approved() {
	$out = array();
	foreach(dfb_machine_submissions_read() as $entry) {
		if($entry['status'] === 'approved' && $entry['terminalId'] !== '') {
			$out[] = $entry;
		}
	}
	usort($out, function ($a, $b) {
		return $a['reviewedAt'] > $b['reviewedAt'] ? -1 : 1;
	});
	return $out;
}

/**
 * 两点间球面距离（公里）。
 *
 * @param float $lat1
 * @param float $lng1
 * @param float $lat2
 * @param float $lng2
 * @return float
 */
function dfb_geo_distance_km($lat1, $lng1, $lat2, $lng2) {
	$lat1 = deg2rad(floatval($lat1));
	$lng1 = deg2rad(floatval($lng1));
	$lat2 = deg2rad(floatval($lat2));
	$lng2 = deg2rad(floatval($lng2));
	$dlat = $lat2 - $lat1;
	$dlng = $lng2 - $lng1;
	$a = sin($dlat / 2) * sin($dlat / 2) + cos($lat1) * cos($lat2) * sin($dlng / 2) * sin($dlng / 2);
	$c = 2 * atan2(sqrt($a), sqrt(1 - $a));
	return 6371.0 * $c;
}

/**
 * 本地机台是否命中搜索地区。
 *
 * 先按省 / 市 / 区县 / 地址 / 店名做包含匹配；不命中时再按距离
 * （默认 30 公里）判断，避免用户只搜「广州」时漏掉「天河区」的投稿。
 *
 * @param array  $entry
 * @param string $region
 * @param float  $lng 搜索中心经度
 * @param float  $lat 搜索中心纬度
 * @return bool
 */
function dfb_machine_submission_matches_region($entry, $region, $lng = 0, $lat = 0) {
	$region = trim((string)$region);
	if($region !== '') {
		$hay = implode(' ', array(
			isset($entry['placeName']) ? $entry['placeName'] : '',
			isset($entry['province']) ? $entry['province'] : '',
			isset($entry['city']) ? $entry['city'] : '',
			isset($entry['district']) ? $entry['district'] : '',
			isset($entry['address']) ? $entry['address'] : '',
		));
		$found = function_exists('mb_stripos') ? mb_stripos($hay, $region, 0, 'UTF-8') : stripos($hay, $region);
		if($found !== false) {
			return true;
		}
	}
	$elat = isset($entry['latitude']) ? floatval($entry['latitude']) : 0;
	$elng = isset($entry['longitude']) ? floatval($entry['longitude']) : 0;
	if(abs($elat) < 0.000001 || abs($elng) < 0.000001) {
		return false;
	}
	if(abs(floatval($lat)) < 0.000001 || abs(floatval($lng)) < 0.000001) {
		return false;
	}
	return dfb_geo_distance_km($elat, $elng, $lat, $lng) <= 30;
}
