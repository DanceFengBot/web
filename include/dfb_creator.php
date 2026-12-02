<?php

/**
 * 舞小枫 · 舞立方助手 —— 创作者（谱师）数据层
 *
 * 对应 QQ 端 / DcNana 的「创作者」功能：
 *   - GetMakerInfo：创作者信息（等级 / 经验 / 金币 / 认证状态）；
 *   - GetMyPublishMusic：已发布的自制谱列表；
 *   - GetMusicCode：为自制谱生成兑换码（每次调用返回一个）。
 *
 * 所有函数只返回数据结构，由前端渲染；不需要额外的第三方接口。
 *
 * @package dancefengbot
 */

if(!defined('DFB_STANDALONE')) {
	exit('Access Denied');
}

/* 单个谱面一次最多生成的兑换码数量（与 DcNana 的上限一致） */
if(!defined('DFB_MAKER_MAX_CODES')) {
	define('DFB_MAKER_MAX_CODES', 50);
}
/* 全家桶最多覆盖的谱面数量 */
if(!defined('DFB_MAKER_MAX_FAMILY')) {
	define('DFB_MAKER_MAX_FAMILY', 30);
}
/* 网页端作品列表每页数量 */
if(!defined('DFB_MAKER_PAGE_SIZE')) {
	define('DFB_MAKER_PAGE_SIZE', 10);
}

/**
 * 空创作者信息（接口返回 400 / 403 时使用）。
 *
 * @param array $token
 * @return array
 */
function dfb_maker_empty_info($token) {
	return array(
		'ok'               => true,
		'isCreator'        => false,
		'userId'           => isset($token['userId']) ? intval($token['userId']) : 0,
		'userName'         => isset($token['userName']) ? (string)$token['userName'] : '',
		'headimgUrl'       => '',
		'makerGrade'       => 0,
		'makerExp'         => 0,
		'authStatus'       => 0,
		'totalProfit'      => 0,
		'balanceProfit'    => 0,
		'priceLimit'       => 0,
		'shareTimesLimit'  => 0,
	);
}

/**
 * 取创作者的版权信息。
 *
 * 注意：舞立方对普通账号也会返回 200（实测 ``MakerGrade=1``、``AuthStatus=0``、
 * 收益为 0），因此「是否创作者」不能只看请求是否成功，而要结合
 * ``AuthStatus`` / 创作等级 / 历史收益判断。
 *
 * @param array $token
 * @return array
 * @throws DfbError
 */
function dfb_fetch_maker_info($token) {
	$resp = dfb_http_json(
		'GET',
		DFB_CUBE_BASE.'/api/User/GetMakerInfo?getProfit=true',
		dfb_auth_headers($token),
		null,
		25
	);
	if($resp['status'] === 0) {
		throw new DfbError(dfb_http_fail_message($resp), 502);
	}
	if($resp['status'] === 401) {
		throw new DfbError('登录身份已过期，请重新登录。', 403, array('loginRequired' => true));
	}
	if($resp['status'] === 400 || $resp['status'] === 403) {
		return dfb_maker_empty_info($token);
	}
	if($resp['status'] !== 200 || !is_array($resp['data'])) {
		throw new DfbError('创作者信息获取失败（HTTP '.intval($resp['status']).'）', 502);
	}

	$data = $resp['data'];
	$grade = isset($data['MakerGrade']) ? intval($data['MakerGrade']) : 0;
	$auth = isset($data['AuthStatus']) ? intval($data['AuthStatus']) : 0;
	$profit = isset($data['TotalProfit']) ? intval($data['TotalProfit']) : 0;

	return array(
		'ok'              => true,
		/* 与 QQ 端一致：认证状态非 0、创作等级 > 1、历史收益 > 0 都算已开通创作者 */
		'isCreator'       => ($auth !== 0) || ($grade > 1) || ($profit > 0),
		'userId'          => isset($data['UserID']) ? intval($data['UserID']) : 0,
		'userName'        => isset($data['UserName']) ? (string)$data['UserName'] : '',
		'headimgUrl'      => isset($data['HeadimgURL']) ? (string)$data['HeadimgURL'] : '',
		'makerGrade'      => $grade,
		'makerExp'        => isset($data['MakerExp']) ? intval($data['MakerExp']) : 0,
		'authStatus'      => $auth,
		'totalProfit'     => $profit,
		'balanceProfit'   => isset($data['BalaceProfit']) ? intval($data['BalaceProfit']) : 0,
		'priceLimit'      => isset($data['PriceLimit']) ? intval($data['PriceLimit']) : 0,
		'shareTimesLimit' => isset($data['ShareTimesLimit']) ? intval($data['ShareTimesLimit']) : 0,
	);
}

/**
 * 取一页已发布的自制谱。
 *
 * @param array $token
 * @param int   $page
 * @param int   $pagesize
 * @return array
 * @throws DfbError
 */
function dfb_publish_music_page($token, $page = 1, $pagesize = DFB_MAKER_PAGE_SIZE) {
	$page = intval($page);
	if($page < 1) {
		$page = 1;
	}
	$pagesize = intval($pagesize);
	if($pagesize < 1) {
		$pagesize = DFB_MAKER_PAGE_SIZE;
	}
	if($pagesize > 15) {
		$pagesize = 15;
	}

	$resp = dfb_http_json(
		'GET',
		DFB_CUBE_BASE.'/api/MusicData/GetMyPublishMusic?page='.$page.'&pagesize='.$pagesize,
		dfb_auth_headers($token),
		null,
		25
	);
	if($resp['status'] === 0) {
		throw new DfbError(dfb_http_fail_message($resp), 502);
	}
	if($resp['status'] === 401) {
		throw new DfbError('登录身份已过期，请重新登录。', 403, array('loginRequired' => true));
	}
	if($resp['status'] === 400 || $resp['status'] === 403) {
		return array(
			'ok'         => true,
			'items'      => array(),
			'total'      => 0,
			'page'       => $page,
			'pagesize'   => $pagesize,
			'totalPages' => 0,
			'hasMore'    => false,
		);
	}
	if($resp['status'] !== 200 || !is_array($resp['data'])) {
		throw new DfbError('自制谱列表获取失败（HTTP '.intval($resp['status']).'）', 502);
	}

	$data = $resp['data'];
	$rawList = isset($data['List']) && is_array($data['List']) ? $data['List'] : array();
	$items = array();
	foreach($rawList as $row) {
		if(!is_array($row)) {
			continue;
		}
		$tags = array();
		if(isset($row['TagList']) && is_array($row['TagList'])) {
			foreach($row['TagList'] as $tag) {
				if((string)$tag !== '') {
					$tags[] = (string)$tag;
				}
			}
		}
		$items[] = array(
			'musicId'     => isset($row['MusicID']) ? intval($row['MusicID']) : 0,
			'name'        => isset($row['Name']) ? (string)$row['Name'] : '',
			'intro'       => isset($row['GoodsIntro']) ? (string)$row['GoodsIntro'] : '',
			'coverUrl'    => isset($row['PicPath']) ? (string)$row['PicPath'] : '',
			'priceSale'   => isset($row['PriceSale']) ? intval($row['PriceSale']) : 0,
			'clicksRatio' => isset($row['ClicksRatio']) ? (string)$row['ClicksRatio'] : '',
			'downloads'   => isset($row['DownloadCount']) ? intval($row['DownloadCount']) : 0,
			'likes'       => isset($row['LikeCount']) ? intval($row['LikeCount']) : 0,
			'onSale'      => !empty($row['IsOnSale']),
			'tags'        => $tags,
		);
	}

	$total = 0;
	foreach(array('RecordCount', 'Total', 'TotalCount', 'Count') as $key) {
		if(isset($data[$key]) && is_numeric($data[$key])) {
			$total = intval($data[$key]);
			break;
		}
	}
	if($total > 0) {
		$totalPages = intval(ceil($total / $pagesize));
	} else {
		/* 没拿到总数时：本页满页就认为还有下一页 */
		$totalPages = count($items) >= $pagesize ? $page + 1 : $page;
	}
	if($totalPages < $page) {
		$totalPages = $page;
	}

	return array(
		'ok'         => true,
		'items'      => $items,
		'total'      => $total,
		'page'       => $page,
		'pagesize'   => $pagesize,
		'totalPages' => $totalPages,
		'hasMore'    => $page < $totalPages,
	);
}

/**
 * 为一个谱面批量生成兑换码。
 *
 * @param array $token
 * @param int   $musicId
 * @param int   $count
 * @return array
 * @throws DfbError
 */
function dfb_maker_generate_codes($token, $musicId, $count) {
	$musicId = intval($musicId);
	if($musicId <= 0) {
		throw new DfbError('歌曲 ID 不正确', 400);
	}
	$count = intval($count);
	if($count < 1) {
		$count = 1;
	}
	if($count > DFB_MAKER_MAX_CODES) {
		$count = DFB_MAKER_MAX_CODES;
	}

	/* 生成数量较多时逐个请求会花些时间，放宽脚本执行上限（不允许时忽略） */
	@set_time_limit(180);

	$codes = array();
	$failed = 0;
	$consecutive = 0;
	for($index = 0; $index < $count; $index++) {
		$resp = dfb_http_json(
			'GET',
			DFB_CUBE_BASE.'/api/MusicData/GetMusicCode?musicId='.$musicId.'&cnt='.$index,
			dfb_auth_headers($token),
			null,
			25
		);
		if($resp['status'] === 0) {
			if(!$codes) {
				throw new DfbError(dfb_http_fail_message($resp), 502);
			}
			break;
		}
		$code = '';
		if($resp['status'] === 200 && is_array($resp['data']) && !empty($resp['data']['Code'])) {
			$code = trim((string)$resp['data']['Code']);
		}
		if($code !== '') {
			$codes[] = $code;
			$consecutive = 0;
			continue;
		}
		$failed++;
		$consecutive++;
		if($consecutive >= 3) {
			/* 连续失败通常是没权限 / 不是自己的谱，继续请求没有意义 */
			break;
		}
	}

	if(!$codes) {
		throw new DfbError(
			'兑换码生成失败：可能这首歌不是你发布的，或当前账号没有创作者权限',
			400
		);
	}

	return array(
		'ok'        => true,
		'musicId'   => $musicId,
		'requested' => $count,
		'codes'     => $codes,
		'failed'    => $failed,
		'message'   => $failed > 0
			? '部分生成成功：请求 '.$count.' 个，成功 '.count($codes).' 个'
			: '兑换码生成完成',
	);
}

/**
 * 兑换码全家桶：为所有已发布自制谱各生成一个兑换码。
 *
 * @param array $token
 * @return array
 * @throws DfbError
 */
function dfb_maker_family($token) {
	@set_time_limit(300);

	$charts = array();
	$page = 1;
	while(count($charts) < DFB_MAKER_MAX_FAMILY) {
		$result = dfb_publish_music_page($token, $page, 15);
		$items = $result['items'];
		if(!$items) {
			break;
		}
		foreach($items as $item) {
			$charts[] = $item;
			if(count($charts) >= DFB_MAKER_MAX_FAMILY) {
				break;
			}
		}
		if($result['total'] > 0 && $page * 15 >= $result['total']) {
			break;
		}
		if(count($items) < 15) {
			break;
		}
		$page++;
	}

	$items = array();
	$failed = 0;
	foreach($charts as $index => $chart) {
		$resp = dfb_http_json(
			'GET',
			DFB_CUBE_BASE.'/api/MusicData/GetMusicCode?musicId='.intval($chart['musicId']).'&cnt='.$index,
			dfb_auth_headers($token),
			null,
			25
		);
		$code = '';
		if($resp['status'] === 200 && is_array($resp['data']) && !empty($resp['data']['Code'])) {
			$code = trim((string)$resp['data']['Code']);
		}
		if($code === '') {
			$failed++;
			continue;
		}
		$items[] = array(
			'musicId' => intval($chart['musicId']),
			'name'    => (string)$chart['name'],
			'code'    => $code,
		);
	}

	return array(
		'ok'      => true,
		'items'   => $items,
		'failed'  => $failed,
		'total'   => count($charts),
		'limited' => count($charts) >= DFB_MAKER_MAX_FAMILY,
		'message' => count($charts) === 0
			? '还没有发布过自制谱'
			: ($failed > 0
				? '部分生成成功：共 '.count($charts).' 首，成功 '.count($items).' 首'
				: '兑换码全家桶生成完成'),
	);
}
