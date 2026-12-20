<?php

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Support\Facades\Log;
use Overtrue\EasySms\EasySms;
use Overtrue\EasySms\Exceptions\InvalidArgumentException;
use Overtrue\EasySms\Exceptions\NoGatewayAvailableException;
use Plank\Mediable\Exceptions\MediaUploadException;
use Plank\Mediable\Facades\MediaUploader;
use Plank\Mediable\Media;

/**
 * 判断上传文件内容是否像 HTML/XML 等标记文本（去除 BOM 与空白后以 < 开头）。
 *
 * @param  mixed  $file  上传文件对象
 */
function upload_content_looks_like_markup(mixed $file): bool
{
    $pathname = method_exists($file, 'getPathname') ? $file->getPathname() : null;

    if (! is_string($pathname) || ! is_file($pathname)) {
        return false;
    }

    $prefix = ltrim((string) file_get_contents($pathname, false, null, 0, 4096), "\xEF\xBB\xBF \t\r\n\0");

    return str_starts_with($prefix, '<');
}

/**
 * 上传图片或文件到媒体库。
 *
 * @param  mixed  $uploadedFile  上传文件对象
 * @param  array<string, mixed>  $options  上传选项
 */
function upload_images($uploadedFile, array $options = []): false|Media
{
    try {
        // 内容像标记文本的文件直接拒绝，避免复用时存入公共磁盘形成存储型 XSS。
        if (upload_content_looks_like_markup($uploadedFile)) {
            return false;
        }
        // 获取上传类型和允许的媒体类型
        $type = $options['type'] ?? 'images';
        $allowedTypes = $type === 'images'
            ? [Media::TYPE_IMAGE]
            : getAllowedAggregateTypes($type);
        $directory = (string) ($options['directory'] ?? 'uploads');
        // 仅保留安全的路径片段，避免目录参数被传入 ../ 等片段造成路径穿越。
        $segments = array_values(array_filter(
            explode('/', str_replace('\\', '/', $directory)),
            static fn (string $segment): bool => $segment !== '' && $segment !== '..' && preg_match('/^[A-Za-z0-9_-]+$/', $segment) === 1
        ));
        $directory = $segments === [] ? 'uploads' : implode('/', $segments);

        // 基础配置
        $disk = (string) (config('mediable.default_disk') ?: config('filesystems.default', 'public'));
        $uploader = MediaUploader::fromSource($uploadedFile)
            ->toDisk($disk)
            ->toDirectory("{$directory}/".date('Y/m/d')) // 按类型和日期存储
            ->setStrictTypeChecking(true) // 内容类型与扩展名必须一致，拒绝多态文件绕过
            ->setAllowedAggregateTypes($allowedTypes); // 设置允许的文件类型

        // 保留原始文件名配置
        if (($options['keep_original_name'] ?? false) === true) {
            $uploader->useFilename(pathinfo($uploadedFile->getClientOriginalName(), PATHINFO_FILENAME));
        } else {
            $uploader->useHashForFilename('sha1'); // 使用 SHA1 哈希命名文件
        }

        // 执行上传
        $media = $uploader->upload();

        return $media;
    } catch (MediaUploadException $e) {
        // 异常处理
        //        Log::error('upload_images文件上传失败: ' . $e->getMessage());
        return false;
    }
}

/**
 * 根据类型编码获取上传类型。
 *
 * @param  int|null  $typeCode  类型编码
 */
function getUploadType(?int $typeCode): string
{
    return match ($typeCode) {
        0 => 'images', // 图片
        1 => 'files',  // 文件
        2 => 'media',  // 音视频
        default => 'images', // 默认为图片
    };
}

/**
 * 获取上传类型对应的允许媒体聚合类型。
 *
 * @param  string  $type  上传类型
 */
function getAllowedAggregateTypes(string $type): array
{
    return match ($type) {
        // 图片类型不含 SVG 矢量图，避免可执行脚本的 SVG 被存入公共磁盘形成存储型 XSS。
        'images' => [Media::TYPE_IMAGE],
        'files' => [Media::TYPE_PDF, Media::TYPE_DOCUMENT, Media::TYPE_ARCHIVE, Media::TYPE_SPREADSHEET,
            Media::TYPE_PRESENTATION],
        'media' => [Media::TYPE_AUDIO, Media::TYPE_VIDEO],
        default => [Media::TYPE_IMAGE], // 默认只允许图片
    };
}

/**
 * 隐藏银行卡号中间位。
 *
 * @param  string  $number  银行卡号
 * @param  string  $maskingCharacter  掩码字符
 */
function addMaskCC(string $number, string $maskingCharacter = '*'): string
{
    return substr($number, 0, 4).str_repeat($maskingCharacter, strlen($number) - 8).substr($number, -4);
}

/**
 * 隐藏手机号中间位。
 *
 * @param  string  $mobile  手机号
 * @param  string  $maskingCharacter  掩码字符
 */
function addMaskMobile(string $mobile, string $maskingCharacter = '*'): string
{
    return substr($mobile, 0, 3).str_repeat($maskingCharacter, strlen($mobile) - 7).substr($mobile, -4);
}

/**
 * 按精度截断小数位（不四舍五入）。
 *
 * @param  float  $num  数值
 * @param  int  $precision  保留位数
 */
function number_fixed(float $num, int $precision = 2): float|int
{
    return (int) ($num * pow(10, $precision)) / pow(10, $precision);
}

/**
 * 提取二维数组中的唯一 ID 列表。
 *
 * @param  array  $data  原始数组
 * @param  string  $key  提取键名
 */
function get_array_ids(array $data, string $key = 'id'): array
{
    $ids = [];
    foreach ($data as $item) {
        $id = $item[$key] ?? false;
        if ($id === false) {
            continue;
        }
        $ids[$id] = 0;
    }

    return array_keys($ids);
}

/**
 * 获取当前服务器出口 IP。
 */
function get_ip(): string
{
    $requestUrl = 'https://members.3322.org/dyndns/getip';
    $curlHandle = curl_init();
    curl_setopt($curlHandle, CURLOPT_URL, $requestUrl);
    curl_setopt($curlHandle, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($curlHandle, CURLOPT_CONNECTTIMEOUT, 5);
    curl_setopt($curlHandle, CURLOPT_TIMEOUT, 10);
    $data = curl_exec($curlHandle);
    curl_close($curlHandle);

    if ($data === false) {
        return '';
    }

    $ip = trim((string) $data);

    // 只接受合法 IP，避免响应内容被当作主机或日志注入继续使用。
    return filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : '';
}

/**
 * 发送短信验证码。
 *
 * @param  string  $mobile  手机号
 * @param  int  $code  验证码
 *
 * @throws InvalidArgumentException
 * @throws NoGatewayAvailableException
 */
function send_sms(string $mobile, int $code): array
{
    // 手机号只允许数字与可选的前导加号，避免特殊字符注入网关查询参数。
    if (preg_match('/^\+?[0-9]{5,20}$/', $mobile) !== 1) {
        throw new InvalidArgumentException('手机号格式不正确');
    }

    $sign = config('easysms.sms_sign_name');
    $easySms = new EasySms(config('easysms'));
    // 仅在自定义网关类存在时注册，避免 Class not found 直接致命。
    if (class_exists('QxtGateway')) {
        $easySms->extend('qxt', function ($gatewayConfig) {
            // $gatewayConfig 来自配置文件里的 `gateways.mygateway`
            return new QxtGateway($gatewayConfig);
        });
    }
    $text = '【'.$sign.'】您的验证码是：'.$code.'。请不要把验证码泄露给其他人。';

    return $easySms->send($mobile, $text);
}

/**
 * 生成唯一订单号。
 *
 * @param  string  $model  模型名称（首字母大写）
 * @param  string  $field  订单号查询字段
 */
function createNO(string $model, string $field): bool|string
{
    // 仅允许白名单模型，避免任意类实例化。
    if (! preg_match('/^[A-Za-z][A-Za-z0-9]*$/', $model)) {
        Log::warning('生成单号失败-非法模型名-'.$model);

        return false;
    }
    // 查询字段只允许合法列名，避免字段参数被复用时拼入查询条件造成注入。
    if (! preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $field)) {
        Log::warning('生成单号失败-非法字段名');

        return false;
    }
    // 订单流水号前缀
    $prefix = date('YmdHis');
    for ($i = 0; $i < 10; $i++) {
        // 随机生成 6 位的数字
        $sn = $prefix.str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        // 查询该模型是否已经存在对应订单号
        $modelName = '\\App\\Models\\'.$model;
        if (! class_exists($modelName)) {
            Log::warning('生成单号失败-模型不存在-'.$modelName);

            return false;
        }
        $modelInstance = new $modelName;
        if (! $modelInstance::query()->where($field, $sn)->exists()) {
            return $sn;
        }
    }
    Log::warning('生成单号失败-'.$model.'-'.$field);

    return false;
}

/**
 * 判断字符串是否全为中文。
 *
 * @param  string  $str  待校验字符串
 */
function isAllChinese(string $str): bool
{
    return preg_match('/^[\x{4e00}-\x{9fa5}]+$/u', $str) === 1;
}

/**
 * 判断字符串是否为 URL。
 *
 * @param  string  $url  待校验 URL
 */
function is_url(string $url): bool
{
    return filter_var($url, FILTER_VALIDATE_URL) !== false;
}

/**
 * 格式化数字（万/亿）。
 *
 * @param  int  $number  原始数字
 */
function float_number(int $number): int|string
{
    $length = strlen((string) $number); // 数字长度
    if ($length > 8) { // 亿单位
        $str = substr_replace(floor($number * 0.0000001), '.', -1, 0).'亿';
    } elseif ($length > 4) { // 万单位
        // 截取前俩为
        $str = floor($number * 0.001) * 0.1.'万';
    } else {
        return $number;
    }

    return $str;
}

/**
 * 按指定字段对二维数组排序。
 *
 * @param  array  $array  要排序的数组
 * @param  string  $keys  排序键字段
 * @param  int  $sort  排序类型 SORT_ASC / SORT_DESC
 * @return array 排序后的数组
 */
function arraySort(array $array, string $keys, int $sort = SORT_DESC): array
{
    $keysValue = [];
    foreach ($array as $k => $v) {
        $keysValue[$k] = $v[$keys];
    }
    array_multisort($keysValue, $sort, $array);

    return $array;
}

/**
 * 二分查找法
 *
 * @param  int  $num  数量
 * @param  array  $filter  对应集合
 * @return array<int, mixed>
 */
function priceSearch(int $num, array $filter): array
{
    if (count($filter) === 1) {
        return $filter;
    }
    $half = floor(count($filter) / 2); // 取出中间数

    // 判断数量在哪个区间
    if ($num < $filter[$half]['number']) {
        $filter = array_slice($filter, 0, $half);
    } else {
        $filter = array_slice($filter, $half, count($filter));
    }
    // print_r($filter);
    // 继续递归直到只剩一个元素
    if (count($filter) > 1) {
        $filter = priceSearch($num, $filter);
    }

    return $filter;
}

/**
 * 格式化文件大小
 *
 * @param  int  $filesize  字节
 */
function getFileSize(int $filesize): string
{
    if ($filesize >= 1073741824) {
        $filesize = round($filesize / 1073741824 * 100) / 100 .' GB';
    } elseif ($filesize >= 1048576) {
        $filesize = round($filesize / 1048576 * 100) / 100 .' MB';
    } elseif ($filesize >= 1024) {
        $filesize = round($filesize / 1024 * 100) / 100 .' KB';
    } else {
        $filesize = $filesize.' 字节';
    }

    return $filesize;
}

/**
 * 替换图片域名
 *
 * @param  string|array  $string  原始路径或路径数组
 * @return string|string[]
 */
function replace_domain(array|string $string): array|string
{
    if (config('filesystems.default') === 'public') {
        $domain = config('app.url').'/storage/';

        return str_ireplace($domain, '', $string);
    }

    if (config('filesystems.default') === 'oss') {
        $domain = config('filesystems.disks.oss.url').'/';

        return str_ireplace($domain, '', $string);
    }

    return $string;
}

/**
 * 快递物流查询
 *
 * @return mixed|string
 *
 * @throws GuzzleException
 */
function express(string $express_sn, string $express_code): mixed
{
    $host = 'https://wdexpress.market.alicloudapi.com'; // API 访问链接
    $path = '/gxali'; // API 访问后缀
    $appcode = config('app.aliyun_appcode');

    $client = new Client;
    $response = $client->request('GET', $host.$path, [
        'verify' => true,
        'query' => ['n' => $express_sn, 't' => $express_code], // 查询参数统一编码，避免参数注入
        'headers' => [
            'Authorization' => 'APPCODE '.$appcode,
        ],
    ]);

    $httpCode = $response->getStatusCode();
    switch ($httpCode) {
        case 200:
            $res = json_decode($response->getBody(), true);

            return $res;
        default:
            return '查询异常';
    }
}

/**
 * 身份证核验
 *
 * @param  string  $name  姓名
 * @param  string  $number  身份证号
 */
function eidCheck(string $name, string $number): bool|string
{
    // 阿里云云市场接口 https://market.aliyun.com/products/57000002/cmapi026109.html
    $appcode = config('app.aliyun_appcode');
    $host = 'https://eid.shumaidata.com';
    $path = '/eid/check';
    $method = 'POST';
    $headers = [];
    array_push($headers, 'Authorization:APPCODE '.$appcode);
    // 查询参数统一编码，避免身份证号或姓名中的特殊字符注入额外参数。
    $url = $host.$path.'?'.http_build_query(['idcard' => $number, 'name' => $name]);

    $curl = curl_init();
    curl_setopt($curl, CURLOPT_CUSTOMREQUEST, $method);
    curl_setopt($curl, CURLOPT_URL, $url);
    curl_setopt($curl, CURLOPT_HTTPHEADER, $headers);
    curl_setopt($curl, CURLOPT_FAILONERROR, false);
    curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($curl, CURLOPT_HEADER, false);
    if (str_starts_with($host, 'https://')) {
        curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($curl, CURLOPT_SSL_VERIFYHOST, 2);
    }
    $result = curl_exec($curl);

    return $result;
}
