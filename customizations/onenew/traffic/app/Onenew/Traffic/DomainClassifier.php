<?php

namespace App\Onenew\Traffic;

/** Infers registrable main domain (eTLD+1) and common service labels for domain audit rows. */
final class DomainClassifier
{
    private const MULTI_PART_SUFFIXES = [
        'co.uk' => true, 'org.uk' => true, 'ac.uk' => true, 'gov.uk' => true,
        'com.cn' => true, 'net.cn' => true, 'org.cn' => true, 'gov.cn' => true, 'edu.cn' => true,
        'com.tw' => true, 'org.tw' => true, 'gov.tw' => true, 'edu.tw' => true, 'net.tw' => true,
        'com.hk' => true, 'org.hk' => true, 'gov.hk' => true, 'edu.hk' => true,
        'co.jp' => true, 'ne.jp' => true, 'or.jp' => true, 'go.jp' => true, 'ac.jp' => true,
        'com.sg' => true, 'com.au' => true, 'net.au' => true, 'org.au' => true,
        'co.kr' => true, 'or.kr' => true, 'go.kr' => true,
        'com.br' => true, 'co.in' => true, 'com.my' => true, 'com.tr' => true,
        'com.vn' => true, 'co.id' => true, 'co.th' => true, 'com.mx' => true,
        'co.nz' => true, 'co.za' => true, 'dpdns.org' => true, 'ggff.net' => true, 'us.ci' => true,
    ];

    /** Exact-suffix host overrides checked before root-domain mapping (e.g. gemini.google.com). */
    private const SUBDOMAIN_SERVICES = [
        'gemini.google.com' => ['Gemini', 'gemini.google.com'],
        'aistudio.google.com' => ['Gemini', 'gemini.google.com'],
        'generativelanguage.googleapis.com' => ['Gemini', 'gemini.google.com'],
        'yt3.ggpht.com' => ['YouTube', 'youtube.com'],
        'weixin.qq.com' => ['微信', 'weixin.qq.com'],
    ];

    /** Maps registrable root domains (and CDN/media domains) to [service_name, canonical_root_domain|null]. */
    private const ROOT_SERVICES = [
        // Video & Streaming
        'youtube.com' => ['YouTube', 'youtube.com'],
        'youtu.be' => ['YouTube', 'youtube.com'],
        'googlevideo.com' => ['YouTube', 'youtube.com'],
        'ytimg.com' => ['YouTube', 'youtube.com'],
        'youtube-nocookie.com' => ['YouTube', 'youtube.com'],
        'netflix.com' => ['Netflix', 'netflix.com'],
        'nflxvideo.net' => ['Netflix', 'netflix.com'],
        'nflximg.net' => ['Netflix', 'netflix.com'],
        'nflxext.com' => ['Netflix', 'netflix.com'],
        'nflxso.net' => ['Netflix', 'netflix.com'],
        'disneyplus.com' => ['Disney+', 'disneyplus.com'],
        'bamgrid.com' => ['Disney+', 'disneyplus.com'],
        'dssott.com' => ['Disney+', 'disneyplus.com'],
        'spotify.com' => ['Spotify', 'spotify.com'],
        'scdn.co' => ['Spotify', 'spotify.com'],
        'spotifycdn.com' => ['Spotify', 'spotify.com'],
        'twitch.tv' => ['Twitch', 'twitch.tv'],
        'ttvnw.net' => ['Twitch', 'twitch.tv'],
        'jtvnw.net' => ['Twitch', 'twitch.tv'],
        'bilibili.com' => ['Bilibili', 'bilibili.com'],
        'bilivideo.com' => ['Bilibili', 'bilibili.com'],
        'hdslb.com' => ['Bilibili', 'bilibili.com'],
        'b23.tv' => ['Bilibili', 'bilibili.com'],

        // AI
        'chatgpt.com' => ['ChatGPT', 'chatgpt.com'],
        'openai.com' => ['ChatGPT', 'chatgpt.com'],
        'oaistatic.com' => ['ChatGPT', 'chatgpt.com'],
        'oaiusercontent.com' => ['ChatGPT', 'chatgpt.com'],
        'claude.ai' => ['Claude', 'claude.ai'],
        'anthropic.com' => ['Claude', 'claude.ai'],
        'gemini.google' => ['Gemini', 'gemini.google.com'],
        'deepseek.com' => ['DeepSeek', 'deepseek.com'],
        'grok.com' => ['Grok', 'grok.com'],
        'x.ai' => ['Grok', 'grok.com'],
        'perplexity.ai' => ['Perplexity', 'perplexity.ai'],

        // Social & Messaging
        'instagram.com' => ['Instagram', 'instagram.com'],
        'cdninstagram.com' => ['Instagram', 'instagram.com'],
        'igcdn.com' => ['Instagram', 'instagram.com'],
        'ig.me' => ['Instagram', 'instagram.com'],
        'x.com' => ['X / Twitter', 'x.com'],
        'twitter.com' => ['X / Twitter', 'x.com'],
        'twimg.com' => ['X / Twitter', 'x.com'],
        't.co' => ['X / Twitter', 'x.com'],
        'facebook.com' => ['Facebook', 'facebook.com'],
        'fbcdn.net' => ['Facebook', 'facebook.com'],
        'fb.com' => ['Facebook', 'facebook.com'],
        'messenger.com' => ['Facebook', 'facebook.com'],
        'threads.net' => ['Threads', 'threads.net'],
        'threads.com' => ['Threads', 'threads.net'],
        'whatsapp.com' => ['WhatsApp', 'whatsapp.com'],
        'whatsapp.net' => ['WhatsApp', 'whatsapp.com'],
        'tiktok.com' => ['TikTok', 'tiktok.com'],
        'tiktokcdn.com' => ['TikTok', 'tiktok.com'],
        'tiktokv.com' => ['TikTok', 'tiktok.com'],
        'musical.ly' => ['TikTok', 'tiktok.com'],
        'byteoversea.com' => ['TikTok', 'tiktok.com'],
        'telegram.org' => ['Telegram', 'telegram.org'],
        't.me' => ['Telegram', 'telegram.org'],
        'telegra.ph' => ['Telegram', 'telegram.org'],
        'telesco.pe' => ['Telegram', 'telegram.org'],
        'discord.com' => ['Discord', 'discord.com'],
        'discordapp.com' => ['Discord', 'discord.com'],
        'discordapp.net' => ['Discord', 'discord.com'],
        'discord.gg' => ['Discord', 'discord.com'],
        'discord.media' => ['Discord', 'discord.com'],
        'reddit.com' => ['Reddit', 'reddit.com'],
        'redd.it' => ['Reddit', 'reddit.com'],
        'redditmedia.com' => ['Reddit', 'reddit.com'],
        'redditstatic.com' => ['Reddit', 'reddit.com'],
        'xiaohongshu.com' => ['小红书', 'xiaohongshu.com'],
        'xhscdn.com' => ['小红书', 'xiaohongshu.com'],

        // Platforms & Tech
        'github.com' => ['GitHub', 'github.com'],
        'githubusercontent.com' => ['GitHub', 'github.com'],
        'githubassets.com' => ['GitHub', 'github.com'],
        'github.io' => ['GitHub', 'github.com'],
        'google.com' => ['Google', 'google.com'],
        'googleapis.com' => ['Google', 'google.com'],
        'gstatic.com' => ['Google', 'google.com'],
        'googleusercontent.com' => ['Google', 'google.com'],
        'ggpht.com' => ['Google', 'google.com'],
        'gvt1.com' => ['Google', 'google.com'],
        'gvt2.com' => ['Google', 'google.com'],
        'google.com.hk' => ['Google', 'google.com'],
        'google.co.jp' => ['Google', 'google.com'],
        'apple.com' => ['Apple', 'apple.com'],
        'icloud.com' => ['Apple', 'apple.com'],
        'mzstatic.com' => ['Apple', 'apple.com'],
        'cdn-apple.com' => ['Apple', 'apple.com'],
        'aaplimg.com' => ['Apple', 'apple.com'],
        'microsoft.com' => ['Microsoft', 'microsoft.com'],
        'live.com' => ['Microsoft', 'microsoft.com'],
        'office.com' => ['Microsoft', 'microsoft.com'],
        'office365.com' => ['Microsoft', 'microsoft.com'],
        'bing.com' => ['Microsoft', 'microsoft.com'],
        'msn.com' => ['Microsoft', 'microsoft.com'],
        'windows.com' => ['Microsoft', 'microsoft.com'],
        'msedge.net' => ['Microsoft', 'microsoft.com'],
        'amazon.com' => ['Amazon', 'amazon.com'],
        'amazonaws.com' => ['AWS / Amazon', 'amazonaws.com'],
        'cloudfront.net' => ['AWS CloudFront', 'cloudfront.net'],

        // Domestic / SDK
        'zijieapi.com' => ['字节 / 火山', null],
        'volces.com' => ['字节 / 火山', null],
        'byteimg.com' => ['字节 / 火山', null],
        'bytedance.com' => ['字节 / 火山', null],
        'bytedns.com' => ['字节 / 火山', null],
        'bytetos.com' => ['字节 / 火山', null],
        'snssdk.com' => ['字节 / 火山', null],
        'douyin.com' => ['抖音', 'douyin.com'],
        'douyinpic.com' => ['抖音', 'douyin.com'],
        'douyinvod.com' => ['抖音', 'douyin.com'],
        'feishu.cn' => ['飞书', 'feishu.cn'],
        'larkoffice.com' => ['Lark', 'larkoffice.com'],
        'qq.com' => ['腾讯', 'qq.com'],
        'wechat.com' => ['微信', 'wechat.com'],
        'qpic.cn' => ['腾讯', 'qq.com'],
        'gtimg.com' => ['腾讯', 'qq.com'],
        'tencent.com' => ['腾讯', 'tencent.com'],
        'myqcloud.com' => ['腾讯云', 'myqcloud.com'],
        'taobao.com' => ['淘宝', 'taobao.com'],
        'tmall.com' => ['天猫', 'tmall.com'],
        'alicdn.com' => ['阿里', 'alicdn.com'],
        'aliyun.com' => ['阿里云', 'aliyun.com'],
        'alipay.com' => ['支付宝', 'alipay.com'],
    ];

    /** @return array{root_domain: string, service_name: string} */
    public static function classify(string $domain): array
    {
        $host = strtolower(trim($domain, ". \t\r\n"));
        if ($host === '') {
            return ['root_domain' => '', 'service_name' => ''];
        }
        foreach (self::SUBDOMAIN_SERVICES as $suffix => [$service, $canonical]) {
            if ($host === $suffix || str_ends_with($host, '.' . $suffix)) {
                return ['root_domain' => $canonical, 'service_name' => $service];
            }
        }
        $root = self::extractRoot($host);
        if (isset(self::ROOT_SERVICES[$root])) {
            [$service, $canonical] = self::ROOT_SERVICES[$root];
            return ['root_domain' => $canonical ?? $root, 'service_name' => $service];
        }
        return ['root_domain' => $root, 'service_name' => ''];
    }

    public static function extractRoot(string $host): string
    {
        $parts = explode('.', $host);
        $count = count($parts);
        if ($count <= 2) {
            return $host;
        }
        $lastTwo = $parts[$count - 2] . '.' . $parts[$count - 1];
        if (isset(self::MULTI_PART_SUFFIXES[$lastTwo]) && $count >= 3) {
            return $parts[$count - 3] . '.' . $lastTwo;
        }
        return $lastTwo;
    }
}
