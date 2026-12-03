@extends('layouts.app')

@section('content')
@php
    $appConfig = [
        'initialClientUuid' => $initialClientUuid,
        'initialHistory' => $initialHistory,
        'initialRecord' => $initialRecord,
        'requestedToken' => $requestedToken,
        'clientsMeta' => $clientsMeta,
        'retentionDays' => $retentionDays,
        'notice' => $notice,
        'routes' => [
            'convert' => route('converter.store'),
            'history' => route('converter.history'),
            'recordBase' => url('/records'),
        ],
    ];
@endphp

<div
    x-data="converterApp(@js($appConfig))"
    @keydown.escape.window="drawerOpen = false; nodeQrModalOpen = false"
    class="min-h-screen flex flex-col"
>
    {{-- Top Glass Navigation Bar --}}
    <header class="sticky top-0 z-30 h-14 border-b border-zinc-200/80 dark:border-white/[0.07] bg-white/75 dark:bg-[#07090e]/75 backdrop-blur-xl">
        <div class="mx-auto max-w-5xl px-4 sm:px-6 h-full flex items-center justify-between gap-3">
            {{-- Brand --}}
            <a href="{{ route('converter.index') }}" @click.prevent="startNewConversion()" class="flex items-center gap-2.5 group">
                <div class="relative w-8 h-8 rounded-lg bg-gradient-to-br from-sky-400 via-blue-500 to-indigo-600 flex items-center justify-center shadow-[0_0_20px_-4px_rgba(56,189,248,0.65)] group-hover:scale-105 transition-transform">
                    <svg class="w-4 h-4 text-white" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M6.75 7.5l3 2.25-3 2.25m4.5 0h3m-9 8.25h13.5A2.25 2.25 0 0 0 21 18V6a2.25 2.25 0 0 0-2.25-2.25H5.25A2.25 2.25 0 0 0 3 6v12a2.25 2.25 0 0 0 2.25 2.25Z" />
                    </svg>
                </div>
                <div class="flex items-baseline gap-2">
                    <span class="font-bold text-[15px] tracking-tight text-zinc-950 dark:text-white">ProtoKit</span>
                    <span class="hidden sm:inline-block text-[10px] font-mono uppercase tracking-widest text-zinc-400 dark:text-zinc-500">/ proxy hub</span>
                </div>
            </a>

            {{-- Right Actions --}}
            <div class="flex items-center gap-2">
                {{-- Session UUID Pill --}}
                <button
                    type="button"
                    @click="copyText(clientUuid, '用户 UUID', 'header_uuid')"
                    class="hidden md:inline-flex items-center gap-2 h-8 px-2.5 rounded-lg border border-zinc-200/80 dark:border-white/[0.08] bg-zinc-100/60 dark:bg-white/[0.03] hover:bg-zinc-200/60 dark:hover:bg-white/[0.06] text-xs font-mono text-zinc-600 dark:text-zinc-400 transition-colors cursor-pointer"
                    title="点击复制浏览器专属 UUID"
                >
                    <span class="w-1.5 h-1.5 rounded-full bg-emerald-400 shadow-[0_0_8px_rgba(52,211,153,0.9)]"></span>
                    <span x-text="copiedKey === 'header_uuid' ? 'COPIED' : (clientUuid ? clientUuid.slice(0, 8) : '--------')"></span>
                </button>

                {{-- Theme Toggle --}}
                <button
                    type="button"
                    @click="toggleTheme()"
                    class="inline-flex items-center justify-center w-8 h-8 rounded-lg border border-zinc-200/80 dark:border-white/[0.08] bg-zinc-100/60 dark:bg-white/[0.03] hover:bg-zinc-200/60 dark:hover:bg-white/[0.07] text-zinc-600 dark:text-zinc-300 transition-colors cursor-pointer"
                    :title="theme === 'dark' ? '切换浅色外观' : '切换深色科技外观'"
                >
                    <svg x-show="theme === 'dark'" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 3v2.25m6.364.386-1.591 1.591M21 12h-2.25m-.386 6.364-1.591-1.591M12 18.75V21m-4.773-4.227-1.591 1.591M5.25 12H3m4.227-4.773L5.636 5.636M15.75 12a3.75 3.75 0 1 1-7.5 0 3.75 3.75 0 0 1 7.5 0Z" />
                    </svg>
                    <svg x-show="theme === 'light'" x-cloak class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M21.752 15.002A9.72 9.72 0 0 1 18 15.75c-5.385 0-9.75-4.365-9.75-9.75 0-1.33.266-2.597.748-3.752A9.753 9.753 0 0 0 3 11.25C3 16.635 7.365 21 12.75 21a9.753 9.753 0 0 0 9.002-5.998Z" />
                    </svg>
                </button>

                {{-- History Drawer Trigger --}}
                <button
                    type="button"
                    @click="openDrawer()"
                    class="inline-flex items-center gap-2 h-8 px-3 rounded-lg border border-sky-500/30 dark:border-sky-400/25 bg-sky-500/10 hover:bg-sky-500/15 text-sky-600 dark:text-sky-300 text-xs font-medium transition-colors cursor-pointer"
                >
                    <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6h4.5m4.5 0a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z" />
                    </svg>
                    <span>历史记录</span>
                    <span
                        x-show="history.length > 0"
                        x-cloak
                        x-text="history.length"
                        class="px-1.5 py-0.2 rounded-md bg-sky-500/20 text-sky-700 dark:text-sky-200 font-mono text-[11px]"
                    ></span>
                </button>
            </div>
        </div>
    </header>

    {{-- Main Workspace --}}
    <main class="flex-1 mx-auto w-full max-w-5xl px-4 sm:px-6 py-8 sm:py-10 space-y-7">
        {{-- Minimalist Tech Hero --}}
        <section class="flex flex-col sm:flex-row sm:items-end justify-between gap-4">
            <div class="space-y-2">
                <div class="inline-flex items-center gap-2 px-2.5 py-1 rounded-full border border-zinc-200 dark:border-white/[0.08] bg-white/70 dark:bg-white/[0.03] text-[11px] font-mono text-zinc-600 dark:text-zinc-400">
                    <span class="w-1.5 h-1.5 rounded-full bg-sky-400 animate-pulse"></span>
                    <span>SS · SSR · VLESS · VMESS · TROJAN · HY2 · TUIC · SOCKS5</span>
                </div>
                <h1 class="text-2xl sm:text-3xl font-bold tracking-tight text-zinc-950 dark:text-white">
                    极简代理协议转换
                </h1>
                <p class="text-sm text-zinc-500 dark:text-zinc-400">
                    粘贴批量节点，即时生成多端 HTTP 订阅直链与扫码导入二维码。
                </p>
            </div>

            <div class="inline-flex items-center gap-2 self-start sm:self-end px-3 py-1.5 rounded-lg border border-amber-500/20 bg-amber-500/[0.07] text-amber-700 dark:text-amber-300/90 text-xs">
                <svg class="w-3.5 h-3.5 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6h4.5m4.5 0a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z" />
                </svg>
                <span>最长保留 {{ $retentionDays }} 天 · 到期自动软删除</span>
            </div>
        </section>

        {{-- IDE-Style Input Console --}}
        <section class="pk-surface rounded-2xl overflow-hidden focus-within:border-sky-500/40 transition-colors">
            <form action="{{ route('converter.store') }}" method="POST" @submit.prevent="submitConversion()">
                @csrf
                <input type="hidden" name="client_uuid" :value="clientUuid">

                {{-- Console Top Chrome --}}
                <div class="px-4 sm:px-5 py-3 border-b border-zinc-200/80 dark:border-white/[0.07] bg-zinc-50/70 dark:bg-white/[0.02] flex flex-wrap items-center justify-between gap-3">
                    <div class="flex items-center gap-3 flex-1 min-w-[200px]">
                        <div class="hidden sm:flex items-center gap-1.5 shrink-0">
                            <span class="w-2.5 h-2.5 rounded-full bg-zinc-300 dark:bg-white/15"></span>
                            <span class="w-2.5 h-2.5 rounded-full bg-zinc-300 dark:bg-white/15"></span>
                            <span class="w-2.5 h-2.5 rounded-full bg-zinc-300 dark:bg-white/15"></span>
                        </div>
                        <div class="h-4 w-px bg-zinc-200 dark:bg-white/10 hidden sm:block"></div>
                        <input
                            type="text"
                            name="title"
                            x-model="title"
                            maxlength="100"
                            placeholder="配置标题（可选，留空自动命名）"
                            class="w-full bg-transparent text-sm font-medium text-zinc-900 dark:text-zinc-100 placeholder:text-zinc-400 dark:placeholder:text-zinc-500 focus:outline-none"
                        >
                    </div>

                    <div class="flex items-center gap-1.5 shrink-0">
                        <span class="px-2 py-0.5 rounded-md bg-zinc-200/70 dark:bg-white/[0.06] font-mono text-[11px] text-zinc-600 dark:text-zinc-400" x-text="lineCount + ' / {{ $maxProxies }} LINES'"></span>

                        <button
                            x-show="activeRecord"
                            x-cloak
                            type="button"
                            @click="startNewConversion()"
                            class="px-2.5 py-1 rounded-md text-xs text-sky-600 dark:text-sky-400 hover:bg-sky-500/10 transition-colors cursor-pointer"
                        >
                            + 新建
                        </button>
                        <button
                            type="button"
                            @click="fillSample()"
                            class="px-2.5 py-1 rounded-md text-xs text-zinc-600 dark:text-zinc-400 hover:text-zinc-900 dark:hover:text-white hover:bg-zinc-200/60 dark:hover:bg-white/[0.06] transition-colors cursor-pointer"
                        >
                            填入示例
                        </button>
                        <button
                            type="button"
                            @click="clearForm()"
                            class="px-2.5 py-1 rounded-md text-xs text-zinc-500 hover:text-rose-500 hover:bg-rose-500/10 transition-colors cursor-pointer"
                        >
                            清空
                        </button>
                    </div>
                </div>

                {{-- Code-Style Input Area --}}
                <div class="relative">
                    <textarea
                        name="raw_input"
                        x-model="rawInput"
                        rows="8"
                        spellcheck="false"
                        @keydown.meta.enter.prevent="submitConversion()"
                        @keydown.ctrl.enter.prevent="submitConversion()"
                        placeholder="每行粘贴一条代理节点，支持多协议混排或直接粘贴 Base64 订阅内容：
ss://YWVzLTI1Ni1nY206cGFzc3dvcmQ=@198.51.100.10:8388#HK-SS01
vless://uuid@example.com:443?security=reality&sni=www.microsoft.com&fp=chrome&pbk=...&type=tcp&flow=xtls-rprx-vision#US-Reality
hy2://password@203.0.113.20:8443?sni=bing.com&insecure=1#JP-HY2
vmess://... / trojan://... / tuic://... / socks5://user:pass@ip:port / ip:port:user:pass

提示：所有提交记录与订阅链接最长保留 {{ $retentionDays }} 天，超过 {{ $retentionDays }} 天将自动软删除，历史不可见且无法继续请求。"
                        class="w-full px-4 sm:px-5 py-4 bg-transparent font-mono text-[13px] leading-6 text-zinc-800 dark:text-zinc-100 placeholder:text-zinc-400 dark:placeholder:text-zinc-600 focus:outline-none resize-y min-h-[190px] pk-scroll"
                    ></textarea>
                </div>

                {{-- Error Banner --}}
                <div x-show="errorMessage" x-cloak class="mx-4 sm:mx-5 mb-4 px-3.5 py-2.5 rounded-xl border border-rose-500/30 bg-rose-500/10 text-rose-600 dark:text-rose-300 text-xs flex items-center gap-2">
                    <svg class="w-4 h-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m9-.75a9 9 0 1 1-18 0 9 9 0 0 1 18 0Zm-9 3.75h.008v.008H12v-.008Z" />
                    </svg>
                    <span x-text="errorMessage"></span>
                </div>

                {{-- Console Footer Action Bar --}}
                <div class="px-4 sm:px-5 py-3 border-t border-zinc-200/80 dark:border-white/[0.07] bg-zinc-50/70 dark:bg-white/[0.015] flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                    <div class="flex flex-wrap items-center gap-1.5 text-[11px] font-mono text-zinc-500 dark:text-zinc-500">
                        <span class="px-2 py-0.5 rounded bg-zinc-200/60 dark:bg-white/[0.04]">ss://</span>
                        <span class="px-2 py-0.5 rounded bg-zinc-200/60 dark:bg-white/[0.04]">vless://</span>
                        <span class="px-2 py-0.5 rounded bg-zinc-200/60 dark:bg-white/[0.04]">vmess://</span>
                        <span class="px-2 py-0.5 rounded bg-zinc-200/60 dark:bg-white/[0.04]">trojan://</span>
                        <span class="px-2 py-0.5 rounded bg-zinc-200/60 dark:bg-white/[0.04]">hy2://</span>
                        <span class="px-2 py-0.5 rounded bg-zinc-200/60 dark:bg-white/[0.04]">tuic://</span>
                        <span class="px-2 py-0.5 rounded bg-zinc-200/60 dark:bg-white/[0.04]">socks5://</span>
                        <span class="px-2 py-0.5 rounded bg-zinc-200/60 dark:bg-white/[0.04]">Base64 订阅</span>
                        <span class="hidden md:inline-block px-2 py-0.5 rounded text-zinc-400 dark:text-zinc-500">Ctrl/⌘ + Enter 快速生成</span>
                    </div>

                    <button
                        type="submit"
                        :disabled="submitting"
                        class="pk-btn-primary inline-flex items-center justify-center gap-2 h-10 px-6 rounded-xl text-sm font-medium disabled:opacity-60 cursor-pointer"
                    >
                        <svg x-show="submitting" x-cloak class="w-4 h-4 animate-spin" fill="none" viewBox="0 0 24 24">
                            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"></path>
                        </svg>
                        <svg x-show="!submitting" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M3.75 13.5l10.5-11.25L12 10.5h8.25L9.75 21.75 12 13.5H3.75Z" />
                        </svg>
                        <span x-text="submitting ? '解析生成中...' : '解析并生成多端订阅'"></span>
                    </button>
                </div>
            </form>
        </section>

        {{-- Skipped / Invalid Lines Notice --}}
        <section x-show="invalidLines.length > 0" x-cloak class="rounded-xl border border-amber-500/25 bg-amber-500/[0.07] overflow-hidden">
            <button
                type="button"
                @click="showInvalidDetails = !showInvalidDetails"
                class="w-full px-4 py-2.5 flex items-center justify-between text-xs text-amber-700 dark:text-amber-300 cursor-pointer"
            >
                <span class="flex items-center gap-2">
                    <svg class="w-4 h-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m-9.303 3.376c-.866 1.5.217 3.374 1.948 3.374h14.71c1.73 0 2.813-1.874 1.948-3.374L13.949 3.378c-.866-1.5-3.032-1.5-3.898 0L2.697 16.126ZM12 15.75h.007v.008H12v-.008Z" />
                    </svg>
                    <span>已自动跳过 <strong x-text="invalidLines.length"></strong> 行无效格式</span>
                </span>
                <span class="font-mono text-[11px]" x-text="showInvalidDetails ? '收起' : '查看详情'"></span>
            </button>
            <div x-show="showInvalidDetails" x-transition class="px-4 pb-3 border-t border-amber-500/15 pt-2.5 overflow-x-auto">
                <table class="w-full text-left text-xs font-mono">
                    <tbody class="divide-y divide-amber-500/10">
                        <template x-for="err in invalidLines" :key="err.line + '-' + err.raw">
                            <tr>
                                <td class="py-1.5 pr-3 text-amber-600 dark:text-amber-400" x-text="'L' + err.line"></td>
                                <td class="py-1.5 pr-3 text-zinc-700 dark:text-zinc-300 max-w-xs truncate" x-text="err.raw"></td>
                                <td class="py-1.5 font-sans text-zinc-500 dark:text-zinc-400" x-text="err.reason"></td>
                            </tr>
                        </template>
                    </tbody>
                </table>
            </div>
        </section>

        {{-- Result Studio --}}
        <section id="result-section" x-show="activeRecord" x-cloak class="space-y-4">
            <div class="pk-surface rounded-2xl overflow-hidden">
                {{-- Telemetry Header --}}
                <div class="px-5 py-4 border-b border-zinc-200/80 dark:border-white/[0.07] flex flex-col md:flex-row md:items-center justify-between gap-3">
                    <div class="space-y-1">
                        <div class="flex flex-wrap items-center gap-2">
                            <h2 class="text-base sm:text-lg font-semibold tracking-tight text-zinc-950 dark:text-white" x-text="activeRecord?.title"></h2>
                            <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-md bg-emerald-500/10 border border-emerald-500/20 text-emerald-600 dark:text-emerald-400 text-[11px] font-mono">
                                <span x-text="(activeRecord?.proxy_count || 0) + ' NODES'"></span>
                            </span>
                            <span class="inline-flex items-center px-2 py-0.5 rounded-md bg-amber-500/10 border border-amber-500/20 text-amber-700 dark:text-amber-300 text-[11px]" x-text="activeRecord?.remaining_human"></span>
                        </div>
                        <div class="flex flex-wrap items-center gap-x-4 gap-y-1 text-[11px] font-mono text-zinc-500 dark:text-zinc-400">
                            <span>CREATED <span x-text="activeRecord?.created_at"></span></span>
                            <span>EXPIRES <span x-text="activeRecord?.expires_at"></span></span>
                            <span>HITS <span x-text="activeRecord?.hit_count || 0"></span></span>
                        </div>
                    </div>

                    <div class="flex items-center gap-2 shrink-0">
                        <button
                            type="button"
                            @click="copyText(activeRecord?.page_url, '记录页链接', 'page_url')"
                            class="h-8 px-3 rounded-lg border border-zinc-200 dark:border-white/[0.08] bg-white/60 dark:bg-white/[0.03] hover:bg-zinc-100 dark:hover:bg-white/[0.07] text-xs text-zinc-700 dark:text-zinc-300 transition-colors cursor-pointer"
                            x-text="copiedKey === 'page_url' ? '✓ 已复制' : '复制记录链接'"
                        ></button>
                        <button
                            type="button"
                            @click="deleteRecord(activeRecord?.token)"
                            class="h-8 px-3 rounded-lg border border-rose-500/25 bg-rose-500/10 hover:bg-rose-500/20 text-xs text-rose-600 dark:text-rose-400 transition-colors cursor-pointer"
                        >
                            软删除
                        </button>
                    </div>
                </div>

                {{-- Segmented Client Switcher --}}
                <div class="px-5 pt-4 pb-3 border-b border-zinc-200/80 dark:border-white/[0.06] overflow-x-auto pk-scroll">
                    <div role="tablist" class="inline-flex items-center gap-1 p-1 rounded-xl bg-zinc-100 dark:bg-white/[0.04] border border-zinc-200/70 dark:border-white/[0.06] min-w-max">
                        @foreach($clientsMeta as $clientKey => $meta)
                            <button
                                type="button"
                                role="tab"
                                @click="switchClient('{{ $clientKey }}')"
                                :class="activeClient === '{{ $clientKey }}'
                                    ? 'bg-white dark:bg-zinc-800/95 text-zinc-950 dark:text-white shadow-sm ring-1 ring-zinc-200/80 dark:ring-white/10'
                                    : 'text-zinc-500 dark:text-zinc-400 hover:text-zinc-800 dark:hover:text-zinc-200'"
                                class="px-3 py-1.5 rounded-lg text-xs font-medium inline-flex items-center gap-1.5 transition-all cursor-pointer"
                            >
                                <span>{{ $meta['short'] }}</span>
                                <span
                                    :class="activeClient === '{{ $clientKey }}'
                                        ? 'text-sky-600 dark:text-sky-400'
                                        : 'text-zinc-400 dark:text-zinc-500'"
                                    class="font-mono text-[10px]"
                                >{{ $meta['badge'] }}</span>
                            </button>
                        @endforeach
                    </div>
                </div>

                {{-- Active Client Bento Workspace --}}
                <div class="p-5 sm:p-6" x-show="currentClientData">
                    <div class="grid grid-cols-1 lg:grid-cols-12 gap-6 items-start">
                        {{-- Left Bento: Endpoint & Controls --}}
                        <div class="lg:col-span-7 space-y-5">
                            <div class="space-y-1">
                                <div class="flex flex-wrap items-center gap-2">
                                    <h3 class="text-base font-semibold text-zinc-950 dark:text-white" x-text="currentClientData?.label"></h3>
                                    <span class="px-2 py-0.5 rounded bg-sky-500/10 border border-sky-500/20 text-sky-600 dark:text-sky-300 font-mono text-[11px]" x-text="currentClientData?.badge"></span>
                                    <span
                                        x-show="currentClientData?.rules_count"
                                        x-cloak
                                        class="px-2 py-0.5 rounded bg-emerald-500/10 border border-emerald-500/20 text-emerald-600 dark:text-emerald-300 font-mono text-[11px]"
                                        x-text="(currentClientData?.rules_count || 0) + ' RULES'"
                                    ></span>
                                </div>
                                <p class="text-xs sm:text-sm text-zinc-500 dark:text-zinc-400" x-text="currentClientData?.description"></p>
                            </div>

                            {{-- Client Protocol Compatibility Notice --}}
                            <div
                                x-show="currentClientData?.compatibility_warning"
                                x-cloak
                                class="px-3.5 py-2.5 rounded-xl border border-amber-500/30 bg-amber-500/10 text-amber-700 dark:text-amber-300 text-xs flex items-start gap-2"
                            >
                                <svg class="w-4 h-4 shrink-0 mt-0.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m-9.303 3.376c-.866 1.5.217 3.374 1.948 3.374h14.71c1.73 0 2.813-1.874 1.948-3.374L13.949 3.378c-.866-1.5-3.032-1.5-3.898 0L2.697 16.126ZM12 15.75h.007v.008H12v-.008Z" />
                                </svg>
                                <span x-text="currentClientData?.compatibility_warning"></span>
                            </div>

                            {{-- API-Style Subscription Endpoint Box --}}
                            <div class="space-y-1.5">
                                <div class="flex items-center justify-between text-xs">
                                    <span class="font-medium text-zinc-700 dark:text-zinc-300">HTTP 订阅地址</span>
                                    <span class="font-mono text-[11px] text-zinc-400 dark:text-zinc-500">HTTPS / HTTP READY</span>
                                </div>
                                <div class="flex items-center rounded-xl border border-zinc-200 dark:border-white/[0.09] bg-zinc-50 dark:bg-black/30 overflow-hidden focus-within:border-sky-500/60 transition-colors">
                                    <span class="px-3 py-2.5 text-[11px] font-mono font-semibold text-emerald-600 dark:text-emerald-400 border-r border-zinc-200 dark:border-white/[0.07] bg-emerald-500/[0.06] shrink-0">
                                        GET
                                    </span>
                                    <input
                                        type="text"
                                        readonly
                                        :value="currentClientData?.sub_url || ''"
                                        @focus="$event.target.select()"
                                        class="w-full px-3 py-2.5 bg-transparent font-mono text-xs text-zinc-700 dark:text-zinc-200 focus:outline-none"
                                    >
                                    <button
                                        type="button"
                                        @click="copyText(currentClientData?.sub_url, currentClientData?.short + ' 订阅链接', 'sub_url')"
                                        class="px-3.5 py-2.5 text-xs font-medium border-l border-zinc-200 dark:border-white/[0.07] bg-white dark:bg-white/[0.05] hover:bg-zinc-100 dark:hover:bg-white/[0.1] text-zinc-800 dark:text-zinc-100 transition-colors shrink-0 cursor-pointer"
                                        x-text="copiedKey === 'sub_url' ? '✓ 已复制' : '复制'"
                                    ></button>
                                </div>
                            </div>

                            {{-- Action Buttons --}}
                            <div class="flex flex-wrap items-center gap-2.5">
                                <a
                                    :href="currentClientData?.download_url || '#'"
                                    class="inline-flex items-center gap-1.5 h-9 px-4 rounded-xl border border-zinc-200 dark:border-white/[0.1] bg-white dark:bg-white/[0.04] hover:bg-zinc-50 dark:hover:bg-white/[0.08] text-xs font-medium text-zinc-800 dark:text-zinc-100 transition-colors"
                                >
                                    <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M3 16.5v2.25A2.25 2.25 0 0 0 5.25 21h13.5A2.25 2.25 0 0 0 21 18.75V16.5M16.5 12 12 16.5m0 0L7.5 12m4.5 4.5V3" />
                                    </svg>
                                    <span>HTTP 下载文件</span>
                                </a>

                                <a
                                    x-show="currentClientData?.scheme_url"
                                    :href="currentClientData?.scheme_url || '#'"
                                    class="pk-btn-primary inline-flex items-center gap-1.5 h-9 px-4 rounded-xl text-xs font-medium"
                                >
                                    <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M13.5 6H5.25A2.25 2.25 0 0 0 3 8.25v10.5A2.25 2.25 0 0 0 5.25 21h10.5A2.25 2.25 0 0 0 18 18.75V10.5m-10.5 6L21 3m0 0h-5.25M21 3v5.25" />
                                    </svg>
                                    <span x-text="currentClientData?.scheme_label"></span>
                                </a>

                                <button
                                    type="button"
                                    @click="copyClientConfig('preview_copy')"
                                    class="inline-flex items-center gap-1.5 h-9 px-3.5 rounded-xl text-xs text-zinc-600 dark:text-zinc-400 hover:text-zinc-900 dark:hover:text-white hover:bg-zinc-100 dark:hover:bg-white/[0.06] transition-colors cursor-pointer"
                                >
                                    <span x-text="copiedKey === 'preview_copy' ? '✓ 已复制内容' : '复制配置文本'"></span>
                                </button>
                            </div>

                            {{-- Minimalist Client Guide --}}
                            <div class="rounded-xl border border-zinc-200/80 dark:border-white/[0.06] bg-zinc-50/70 dark:bg-white/[0.02] px-4 py-3 text-xs text-zinc-600 dark:text-zinc-400 leading-relaxed">
                                <span class="font-mono text-[10px] uppercase tracking-wider text-sky-600 dark:text-sky-400 mr-1.5">TIP</span>
                                <span x-show="activeClient === 'clash'">Clash Verge Rev / Mihomo / FlClash / Stash 直接粘贴上方 HTTP 链接或扫右侧码，内置「节点选择 / 绕过选择 / 漏网之鱼」三分组及完整分流规则。</span>
                                <span x-show="activeClient === 'shadowrocket'">打开 iOS Shadowrocket 点左上角扫一扫，扫右侧「一键导入码」添加整批订阅；或点下方「节点明细」扫描单节点码。</span>
                                <span x-show="activeClient === 'v2ray'">v2rayNG / v2rayN / NekoBox 添加订阅分组并粘贴上方链接即可更新，Android 端亦可直接扫码导入。</span>
                                <span x-show="activeClient === 'singbox'">Sing-box (SFI / SFA / SFM) 或 Karing 扫描右侧「一键导入码」或粘贴链接导入完整 JSON。</span>
                                <span x-show="activeClient === 'surge'">Surge 选择「从 URL 下载配置」粘贴上方链接，内置 MANAGED-CONFIG 托管更新头（不支持的 VLESS / SSR 节点已自动跳过）。</span>
                                <span x-show="activeClient === 'quanx'">Quantumult X 在节点资源中添加上方远程链接，或直接点击/扫码「QuanX 添加资源」。</span>
                                <span x-show="activeClient === 'uri'">未编码的标准多协议明文 URI 列表（ss://、vless://、vmess://、trojan://、hysteria2://、tuic://、socks5:// 等），适合剪贴板直接批量粘贴或脚本读取。</span>
                            </div>
                        </div>

                        {{-- Right Bento: Glass QR Code Studio --}}
                        <div class="lg:col-span-5 flex flex-col items-center">
                            <div class="w-full max-w-[280px] rounded-2xl border border-zinc-200/80 dark:border-white/[0.08] bg-zinc-50/80 dark:bg-black/30 p-4 flex flex-col items-center gap-3.5">
                                {{-- QR Mode Segmented Switch --}}
                                <div x-show="currentClientData?.scheme_url" class="grid grid-cols-2 gap-1 p-1 w-full rounded-lg bg-zinc-200/70 dark:bg-white/[0.05]">
                                    <button
                                        type="button"
                                        @click="switchQrMode('scheme')"
                                        :class="qrMode === 'scheme'
                                            ? 'bg-white dark:bg-zinc-800 text-zinc-950 dark:text-white shadow-xs'
                                            : 'text-zinc-500 dark:text-zinc-400 hover:text-zinc-800 dark:hover:text-zinc-200'"
                                        class="py-1 rounded-md text-[11px] font-medium transition-all cursor-pointer"
                                    >
                                        一键导入码
                                    </button>
                                    <button
                                        type="button"
                                        @click="switchQrMode('url')"
                                        :class="qrMode === 'url'
                                            ? 'bg-white dark:bg-zinc-800 text-zinc-950 dark:text-white shadow-xs'
                                            : 'text-zinc-500 dark:text-zinc-400 hover:text-zinc-800 dark:hover:text-zinc-200'"
                                        class="py-1 rounded-md text-[11px] font-medium transition-all cursor-pointer"
                                    >
                                        HTTP 订阅码
                                    </button>
                                </div>

                                {{-- QR Frame with Scanner Reticle Corners --}}
                                <div class="pk-reticle my-1">
                                    <div class="w-48 h-48 rounded-xl bg-white p-2.5 shadow-md flex items-center justify-center">
                                        <template x-if="qrDataUrl">
                                            <img :src="qrDataUrl" alt="订阅二维码" class="w-full h-full object-contain">
                                        </template>
                                        <template x-if="!qrDataUrl">
                                            <span class="text-xs text-zinc-400 text-center px-3">二维码生成中</span>
                                        </template>
                                    </div>
                                </div>

                                <div class="w-full text-center space-y-0.5">
                                    <p class="text-xs font-medium text-zinc-700 dark:text-zinc-200" x-text="qrMode === 'scheme' && currentClientData?.scheme_url ? currentClientData?.scheme_label : 'HTTP 订阅地址二维码'"></p>
                                    <p class="text-[10px] font-mono text-zinc-400 dark:text-zinc-500 truncate px-1" x-text="activeQrContent"></p>
                                </div>

                                <div class="grid grid-cols-2 gap-2 w-full">
                                    <button
                                        type="button"
                                        @click="downloadQrImage()"
                                        class="h-8 rounded-lg border border-zinc-200 dark:border-white/[0.09] bg-white dark:bg-white/[0.04] hover:bg-zinc-100 dark:hover:bg-white/[0.08] text-[11px] font-medium text-zinc-700 dark:text-zinc-200 transition-colors cursor-pointer"
                                    >
                                        保存 PNG
                                    </button>
                                    <button
                                        type="button"
                                        @click="copyText(activeQrContent, '二维码内容', 'qr_content')"
                                        class="h-8 rounded-lg border border-zinc-200 dark:border-white/[0.09] bg-white dark:bg-white/[0.04] hover:bg-zinc-100 dark:hover:bg-white/[0.08] text-[11px] font-medium text-zinc-700 dark:text-zinc-200 transition-colors cursor-pointer"
                                        x-text="copiedKey === 'qr_content' ? '✓ 已复制' : '复制内容'"
                                    ></button>
                                </div>
                            </div>
                        </div>
                    </div>

                    {{-- Collapsible Inspector Footer (Code Preview / Nodes Table) --}}
                    <div class="mt-6 pt-4 border-t border-zinc-200/80 dark:border-white/[0.06]">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <div class="inline-flex items-center gap-1.5">
                                <button
                                    type="button"
                                    @click="toggleDetailTab('preview')"
                                    :class="detailTab === 'preview'
                                        ? 'border-sky-500/40 bg-sky-500/10 text-sky-600 dark:text-sky-300'
                                        : 'border-zinc-200 dark:border-white/[0.08] text-zinc-600 dark:text-zinc-400 hover:text-zinc-900 dark:hover:text-zinc-200'"
                                    class="h-8 px-3 rounded-lg border text-xs font-medium inline-flex items-center gap-1.5 transition-colors cursor-pointer"
                                >
                                    <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M17.25 6.75 22.5 12l-5.25 5.25m-10.5 0L1.5 12l5.25-5.25m7.5-3-4.5 16.5" />
                                    </svg>
                                    <span>配置源码预览</span>
                                </button>

                                <button
                                    type="button"
                                    @click="toggleDetailTab('nodes')"
                                    :class="detailTab === 'nodes'
                                        ? 'border-sky-500/40 bg-sky-500/10 text-sky-600 dark:text-sky-300'
                                        : 'border-zinc-200 dark:border-white/[0.08] text-zinc-600 dark:text-zinc-400 hover:text-zinc-900 dark:hover:text-zinc-200'"
                                    class="h-8 px-3 rounded-lg border text-xs font-medium inline-flex items-center gap-1.5 transition-colors cursor-pointer"
                                >
                                    <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M3.75 12h16.5m-16.5 3.75h16.5M3.75 19.5h16.5M5.625 4.5h12.75a1.875 1.875 0 0 1 0 3.75H5.625a1.875 1.875 0 0 1 0-3.75Z" />
                                    </svg>
                                    <span>节点明细与单节点码</span>
                                    <span class="font-mono text-[11px] opacity-75" x-text="'(' + (activeRecord?.nodes?.length || 0) + ')'"></span>
                                </button>
                            </div>

                            <button
                                x-show="detailTab === 'preview'"
                                type="button"
                                @click="copyClientConfig('code_copy')"
                                class="text-xs text-zinc-500 hover:text-sky-500 transition-colors cursor-pointer"
                                x-text="copiedKey === 'code_copy' ? '✓ 已复制全文' : '复制全文'"
                            ></button>
                        </div>

                        {{-- Source Code Preview --}}
                        <div x-show="detailTab === 'preview'" x-transition class="mt-3">
                            <pre class="rounded-xl border border-zinc-200 dark:border-white/[0.07] bg-zinc-950 text-zinc-200 p-4 text-xs font-mono overflow-x-auto max-h-80 pk-scroll leading-relaxed"><code x-text="currentClientData?.preview || ''"></code></pre>
                        </div>

                        {{-- Parsed Nodes Table --}}
                        <div x-show="detailTab === 'nodes'" x-transition class="mt-3 overflow-x-auto rounded-xl border border-zinc-200 dark:border-white/[0.07] pk-scroll">
                            <table class="w-full text-left text-xs">
                                <thead class="bg-zinc-50 dark:bg-white/[0.03] text-zinc-500 dark:text-zinc-400 border-b border-zinc-200 dark:border-white/[0.07]">
                                    <tr>
                                        <th class="py-2.5 px-3 font-mono font-medium">#</th>
                                        <th class="py-2.5 px-3 font-medium">节点名称</th>
                                        <th class="py-2.5 px-3 font-medium">协议</th>
                                        <th class="py-2.5 px-3 font-medium">服务器地址</th>
                                        <th class="py-2.5 px-3 font-medium">协议参数</th>
                                        <th class="py-2.5 px-3 font-medium text-right">单节点操作</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-zinc-200/70 dark:divide-white/[0.05]">
                                    <template x-for="(node, idx) in (activeRecord?.nodes || [])" :key="node.name + '-' + idx">
                                        <tr class="hover:bg-zinc-50/80 dark:hover:bg-white/[0.02] transition-colors">
                                            <td class="py-2.5 px-3 font-mono text-zinc-400" x-text="idx + 1"></td>
                                            <td class="py-2.5 px-3 font-medium text-zinc-900 dark:text-zinc-100" x-text="node.name"></td>
                                            <td class="py-2.5 px-3">
                                                <span class="px-1.5 py-0.5 rounded bg-sky-500/10 text-sky-600 dark:text-sky-400 font-mono text-[10px] uppercase" x-text="node.type"></span>
                                            </td>
                                            <td class="py-2.5 px-3 font-mono text-zinc-600 dark:text-zinc-300" x-text="node.server + ':' + node.port"></td>
                                            <td class="py-2.5 px-3">
                                                <span class="inline-flex items-center gap-1.5 text-[11px] font-mono text-zinc-600 dark:text-zinc-300">
                                                    <span class="w-1.5 h-1.5 rounded-full bg-emerald-400"></span>
                                                    <span x-text="node.summary || (node.username ? '账密认证' : '免密')"></span>
                                                </span>
                                            </td>
                                            <td class="py-2.5 px-3 text-right">
                                                <div class="inline-flex items-center gap-1.5">
                                                    <button
                                                        type="button"
                                                        @click="copyText(node.uri_standard, '节点 URI')"
                                                        class="px-2 py-1 rounded-md border border-zinc-200 dark:border-white/[0.08] hover:bg-zinc-100 dark:hover:bg-white/[0.06] text-[11px] text-zinc-600 dark:text-zinc-300 cursor-pointer"
                                                    >
                                                        复制
                                                    </button>
                                                    <button
                                                        type="button"
                                                        @click="openNodeQr(node)"
                                                        class="px-2 py-1 rounded-md bg-sky-500/10 border border-sky-500/25 hover:bg-sky-500/20 text-[11px] text-sky-600 dark:text-sky-300 cursor-pointer"
                                                    >
                                                        二维码
                                                    </button>
                                                </div>
                                            </td>
                                        </tr>
                                    </template>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </section>
    </main>

    {{-- Minimal Footer --}}
    <footer class="border-t border-zinc-200/70 dark:border-white/[0.06] mt-auto">
        <div class="mx-auto max-w-5xl px-4 sm:px-6 py-4 flex flex-col sm:flex-row items-center justify-between gap-2 text-[11px] text-zinc-400 dark:text-zinc-500">
            <span class="font-mono">ProtoKit · Multi-Client Proxy Subscription Workbench</span>
            <span>按浏览器 UUID 隔离 · 数据保留 {{ $retentionDays }} 天后自动软删除</span>
        </div>
    </footer>

    {{-- Right-Side History Drawer Backdrop --}}
    <div
        x-show="drawerOpen"
        x-cloak
        x-transition:enter="transition ease-out duration-200"
        x-transition:enter-start="opacity-0"
        x-transition:enter-end="opacity-100"
        x-transition:leave="transition ease-in duration-150"
        x-transition:leave-start="opacity-100"
        x-transition:leave-end="opacity-0"
        @click="drawerOpen = false"
        class="fixed inset-0 z-40 bg-black/55 backdrop-blur-xs"
    ></div>

    {{-- Right-Side History Drawer --}}
    <aside
        x-show="drawerOpen"
        x-cloak
        x-transition:enter="transition ease-out duration-250 transform"
        x-transition:enter-start="translate-x-full"
        x-transition:enter-end="translate-x-0"
        x-transition:leave="transition ease-in duration-200 transform"
        x-transition:leave-start="translate-x-0"
        x-transition:leave-end="translate-x-full"
        class="fixed inset-y-0 right-0 z-50 w-full max-w-md bg-white/95 dark:bg-[#0b0e16]/95 backdrop-blur-2xl border-l border-zinc-200 dark:border-white/[0.09] shadow-2xl flex flex-col"
    >
        {{-- Drawer Header --}}
        <div class="px-5 h-14 border-b border-zinc-200 dark:border-white/[0.07] flex items-center justify-between">
            <div class="flex items-center gap-2">
                <span class="font-semibold text-sm text-zinc-950 dark:text-white">历史记录</span>
                <span class="px-1.5 py-0.5 rounded-md bg-sky-500/10 text-sky-600 dark:text-sky-300 font-mono text-[11px]" x-text="history.length"></span>
            </div>
            <div class="flex items-center gap-1">
                <button
                    type="button"
                    @click="refreshHistory()"
                    :disabled="historyLoading"
                    class="w-8 h-8 rounded-lg inline-flex items-center justify-center text-zinc-500 hover:text-zinc-900 dark:hover:text-white hover:bg-zinc-100 dark:hover:bg-white/[0.06] transition-colors cursor-pointer"
                    title="刷新"
                >
                    <svg :class="historyLoading ? 'animate-spin' : ''" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M16.023 9.348h4.992v-.001M2.985 19.644v-4.992m0 0h4.992m-4.993 0 3.181 3.183a8.25 8.25 0 0 0 13.803-3.7M4.031 9.865a8.25 8.25 0 0 1 13.803-3.7l3.181 3.182m0-4.991v4.99" />
                    </svg>
                </button>
                <button
                    type="button"
                    @click="drawerOpen = false"
                    class="w-8 h-8 rounded-lg inline-flex items-center justify-center text-zinc-500 hover:text-zinc-900 dark:hover:text-white hover:bg-zinc-100 dark:hover:bg-white/[0.06] transition-colors cursor-pointer"
                    title="关闭"
                >
                    <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12" />
                    </svg>
                </button>
            </div>
        </div>

        {{-- Browser UUID Bar --}}
        <div class="px-5 py-3 border-b border-zinc-200 dark:border-white/[0.07] bg-zinc-50/70 dark:bg-white/[0.02] space-y-2">
            <div class="flex items-center justify-between text-[11px]">
                <span class="text-zinc-500 dark:text-zinc-400">当前设备 UUID（本地长期存储）</span>
                <button
                    type="button"
                    @click="showUuidEditor = !showUuidEditor"
                    class="text-sky-600 dark:text-sky-400 hover:underline cursor-pointer"
                    x-text="showUuidEditor ? '取消' : '跨设备恢复'"
                ></button>
            </div>
            <div class="flex items-center gap-2">
                <code class="flex-1 text-[11px] font-mono px-2.5 py-1.5 rounded-lg border border-zinc-200 dark:border-white/[0.08] bg-white dark:bg-black/30 text-zinc-600 dark:text-zinc-300 truncate" x-text="clientUuid"></code>
                <button
                    type="button"
                    @click="copyText(clientUuid, '用户 UUID', 'drawer_uuid')"
                    class="h-7 px-2.5 rounded-lg border border-zinc-200 dark:border-white/[0.08] bg-white dark:bg-white/[0.04] hover:bg-zinc-100 dark:hover:bg-white/[0.08] text-[11px] text-zinc-700 dark:text-zinc-200 shrink-0 cursor-pointer"
                    x-text="copiedKey === 'drawer_uuid' ? '✓' : '复制'"
                ></button>
            </div>
            <div x-show="showUuidEditor" x-cloak class="flex items-center gap-2 pt-1">
                <input
                    type="text"
                    x-model="uuidInput"
                    placeholder="粘贴已有 UUID 同步历史"
                    class="flex-1 h-8 px-2.5 rounded-lg border border-zinc-200 dark:border-white/[0.1] bg-white dark:bg-black/30 font-mono text-xs text-zinc-800 dark:text-zinc-100 focus:outline-none focus:border-sky-500"
                >
                <button type="button" @click="applyCustomUuid()" class="h-8 px-3 rounded-lg bg-sky-500 hover:bg-sky-400 text-white text-xs font-medium cursor-pointer">
                    切换
                </button>
            </div>
        </div>

        {{-- Search Input --}}
        <div class="px-5 pt-3 pb-2">
            <div class="relative">
                <svg class="w-3.5 h-3.5 text-zinc-400 absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                    <path stroke-linecap="round" stroke-linejoin="round" d="m21 21-5.197-5.197m0 0A7.5 7.5 0 1 0 5.196 5.196a7.5 7.5 0 0 0 10.607 10.607Z" />
                </svg>
                <input
                    type="search"
                    x-model="historySearch"
                    placeholder="搜索标题或操作时间..."
                    class="w-full h-9 pl-8 pr-3 rounded-xl border border-zinc-200 dark:border-white/[0.08] bg-zinc-50 dark:bg-white/[0.03] text-xs text-zinc-800 dark:text-zinc-100 placeholder:text-zinc-400 dark:placeholder:text-zinc-500 focus:outline-none focus:border-sky-500/60"
                >
            </div>
        </div>

        {{-- History Items --}}
        <div class="flex-1 overflow-y-auto px-5 py-2 space-y-2 pk-scroll">
            <template x-if="filteredHistory.length === 0">
                <div class="py-16 text-center space-y-2">
                    <div class="w-11 h-11 mx-auto rounded-xl border border-zinc-200 dark:border-white/[0.08] bg-zinc-50 dark:bg-white/[0.03] flex items-center justify-center text-zinc-400">
                        <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.6">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6h4.5m4.5 0a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z" />
                        </svg>
                    </div>
                    <p class="text-sm font-medium text-zinc-600 dark:text-zinc-300">暂无有效历史记录</p>
                    <p class="text-xs text-zinc-400 dark:text-zinc-500">提交节点转换后将自动归档，最长保留 {{ $retentionDays }} 天</p>
                </div>
            </template>

            <template x-for="item in filteredHistory" :key="item.token">
                <div
                    @click="selectHistoryItem(item.token)"
                    :class="activeRecord?.token === item.token
                        ? 'border-sky-500/50 bg-sky-500/[0.08]'
                        : 'border-zinc-200/80 dark:border-white/[0.07] bg-white/60 dark:bg-white/[0.02] hover:border-zinc-300 dark:hover:border-white/[0.15] hover:bg-zinc-50 dark:hover:bg-white/[0.04]'"
                    class="group relative rounded-xl border p-3.5 cursor-pointer transition-all space-y-2"
                >
                    <div class="flex items-start justify-between gap-2">
                        <h3 class="text-sm font-medium text-zinc-900 dark:text-zinc-100 group-hover:text-sky-600 dark:group-hover:text-sky-300 transition-colors line-clamp-2" x-text="item.title"></h3>
                        <button
                            type="button"
                            @click.stop="deleteRecord(item.token)"
                            class="w-6 h-6 rounded-md inline-flex items-center justify-center text-zinc-400 hover:text-rose-500 hover:bg-rose-500/10 opacity-70 sm:opacity-0 sm:group-hover:opacity-100 transition-all shrink-0 cursor-pointer"
                            title="软删除"
                        >
                            <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                <path stroke-linecap="round" stroke-linejoin="round" d="m14.74 9-.346 9m-4.788 0L9.26 9m9.968-3.21c.342.052.682.107 1.022.166m-1.022-.165L18.16 19.673a2.25 2.25 0 0 1-2.244 2.077H8.084a2.25 2.25 0 0 1-2.244-2.077L4.772 5.79m14.456 0a48.108 48.108 0 0 0-3.478-.397m-12 .562c.34-.059.68-.114 1.022-.165m0 0a48.11 48.11 0 0 1 3.478-.397m7.5 0v-.916c0-1.18-.91-2.164-2.09-2.201a51.964 51.964 0 0 0-3.32 0c-1.18.037-2.09 1.022-2.09 2.201v.916m7.5 0a48.667 48.667 0 0 0-7.5 0" />
                            </svg>
                        </button>
                    </div>

                    <div class="flex flex-wrap items-center justify-between gap-2 text-[11px]">
                        <span class="font-mono text-zinc-500 dark:text-zinc-400" x-text="item.created_at"></span>
                        <div class="flex items-center gap-1.5">
                            <span class="px-1.5 py-0.5 rounded bg-zinc-200/70 dark:bg-white/[0.06] font-mono text-[10px] text-zinc-600 dark:text-zinc-300" x-text="item.proxy_count + ' 节点'"></span>
                            <span class="px-1.5 py-0.5 rounded bg-amber-500/10 text-amber-700 dark:text-amber-300 text-[10px]" x-text="item.remaining_human"></span>
                        </div>
                    </div>
                </div>
            </template>
        </div>

        {{-- Drawer Footer --}}
        <div class="px-5 py-3 border-t border-zinc-200 dark:border-white/[0.07] bg-zinc-50/70 dark:bg-white/[0.02] text-[11px] text-zinc-500">
            记录最长保留 {{ $retentionDays }} 天，到期自动软删除且订阅立即失效。
        </div>
    </aside>

    {{-- Single-Node QR Modal --}}
    <div
        x-show="nodeQrModalOpen"
        x-cloak
        class="fixed inset-0 z-50 flex items-center justify-center p-4"
    >
        <div @click="nodeQrModalOpen = false" class="fixed inset-0 bg-black/60 backdrop-blur-xs"></div>
        <div class="relative z-10 w-full max-w-sm rounded-2xl border border-zinc-200 dark:border-white/[0.1] bg-white dark:bg-[#0d1018] shadow-2xl p-5 space-y-4">
            <div class="flex items-center justify-between gap-2">
                <h3 class="font-semibold text-sm text-zinc-950 dark:text-white truncate" x-text="nodeQrTarget?.name || '单节点二维码'"></h3>
                <button type="button" @click="nodeQrModalOpen = false" class="w-7 h-7 rounded-lg inline-flex items-center justify-center text-zinc-400 hover:text-zinc-900 dark:hover:text-white hover:bg-zinc-100 dark:hover:bg-white/[0.06] cursor-pointer">✕</button>
            </div>

            <div x-show="nodeQrTarget?.has_distinct_shadowrocket" class="grid grid-cols-2 gap-1 p-1 rounded-lg bg-zinc-100 dark:bg-white/[0.05]">
                <button
                    type="button"
                    @click="switchNodeQrStyle('shadowrocket')"
                    :class="nodeQrStyle === 'shadowrocket' ? 'bg-white dark:bg-zinc-800 text-zinc-950 dark:text-white shadow-xs' : 'text-zinc-500 dark:text-zinc-400'"
                    class="py-1.5 rounded-md text-[11px] font-medium transition-all cursor-pointer"
                >
                    小火箭 (socks://)
                </button>
                <button
                    type="button"
                    @click="switchNodeQrStyle('standard')"
                    :class="nodeQrStyle === 'standard' ? 'bg-white dark:bg-zinc-800 text-zinc-950 dark:text-white shadow-xs' : 'text-zinc-500 dark:text-zinc-400'"
                    class="py-1.5 rounded-md text-[11px] font-medium transition-all cursor-pointer"
                >
                    标准 (socks5://)
                </button>
            </div>
            <div x-show="!nodeQrTarget?.has_distinct_shadowrocket" class="flex items-center justify-center gap-1.5 text-[11px] font-mono text-zinc-500 dark:text-zinc-400">
                <span class="px-2 py-0.5 rounded bg-sky-500/10 text-sky-600 dark:text-sky-300 uppercase" x-text="nodeQrTarget?.type || ''"></span>
                <span>标准分享链接二维码（支持全端扫码导入）</span>
            </div>

            <div class="flex justify-center py-1">
                <div class="pk-reticle">
                    <div class="w-52 h-52 rounded-xl bg-white p-2.5 shadow-md flex items-center justify-center">
                        <img x-show="nodeQrDataUrl" :src="nodeQrDataUrl" alt="单节点二维码" class="w-full h-full object-contain">
                    </div>
                </div>
            </div>

            <div class="space-y-2">
                <input
                    type="text"
                    readonly
                    :value="nodeQrStyle === 'shadowrocket' ? (nodeQrTarget?.uri_shadowrocket || '') : (nodeQrTarget?.uri_standard || '')"
                    class="w-full h-8 px-2.5 rounded-lg border border-zinc-200 dark:border-white/[0.08] bg-zinc-50 dark:bg-black/30 font-mono text-[11px] text-zinc-600 dark:text-zinc-300 focus:outline-none"
                >
                <button
                    type="button"
                    @click="copyText(nodeQrStyle === 'shadowrocket' ? nodeQrTarget?.uri_shadowrocket : nodeQrTarget?.uri_standard, '单节点 URI')"
                    class="pk-btn-primary w-full h-9 rounded-xl text-xs font-medium cursor-pointer"
                >
                    复制该节点链接
                </button>
            </div>
        </div>
    </div>

    {{-- Minimalist Toast Notifications --}}
    <div class="fixed top-4 right-4 z-[60] flex flex-col gap-2 pointer-events-none max-w-sm">
        <template x-for="t in toasts" :key="t.id">
            <div
                x-transition:enter="transition ease-out duration-200"
                x-transition:enter-start="opacity-0 translate-y-[-6px]"
                x-transition:enter-end="opacity-100 translate-y-0"
                x-transition:leave="transition ease-in duration-150"
                x-transition:leave-start="opacity-100"
                x-transition:leave-end="opacity-0"
                :class="{
                    'border-emerald-500/30 bg-white/95 dark:bg-[#0e1518]/95 text-emerald-700 dark:text-emerald-300': t.type === 'success',
                    'border-rose-500/30 bg-white/95 dark:bg-[#190f14]/95 text-rose-700 dark:text-rose-300': t.type === 'error',
                    'border-amber-500/30 bg-white/95 dark:bg-[#18140d]/95 text-amber-700 dark:text-amber-300': t.type === 'warning',
                    'border-sky-500/30 bg-white/95 dark:bg-[#0d131d]/95 text-sky-700 dark:text-sky-300': t.type === 'info',
                }"
                class="pointer-events-auto px-3.5 py-2.5 rounded-xl border backdrop-blur-xl shadow-lg text-xs font-medium flex items-center gap-2"
            >
                <span
                    :class="{
                        'bg-emerald-400': t.type === 'success',
                        'bg-rose-400': t.type === 'error',
                        'bg-amber-400': t.type === 'warning',
                        'bg-sky-400': t.type === 'info',
                    }"
                    class="w-1.5 h-1.5 rounded-full shrink-0"
                ></span>
                <span x-text="t.message"></span>
            </div>
        </template>
    </div>
</div>
@endsection
