/**
 * Ali-SEO Analytics Bar — скраппер, AI и перетаскиваемые окна
 */
(function ($) {
    'use strict';

    $(window).on('load', function () {
        var $floatingPanel = $('#ali-seo-floating-panel');
        var $keywordsPopup = $('#ali-seo-keywords-popup');
        var currentKeywords = [];

        // Верхний пункт admin bar не должен тормозить рендер страницы.
        // Первый клик загружает данные через AJAX, повторный клик открывает Ali-SEO.
        var $adminBarNode = $('#wp-admin-bar-ali-seo-analytics');
        var $adminBarLink = $adminBarNode.children('.ab-item');
        if ( $adminBarNode.length && $adminBarLink.length ) {
            $adminBarLink.on('click', function (e) {
                if ( $adminBarNode.attr('data-ali-seo-loaded') === '1' || $adminBarLink.hasClass('ali-seo-bar-loading') ) {
                    return;
                }

                e.preventDefault();
                var originalHtml = $adminBarLink.html();
                var pageUrl = $adminBarNode.attr('data-ali-seo-url') || (window.location.origin + window.location.pathname);
                $adminBarLink.addClass('ali-seo-bar-loading').html('<span class="ali-seo-bar-title">Ali-SEO <span class="ali-seo-bar-hint">(загрузка…)</span></span>');

                $.ajax({
                    url: aliSeoBar.ajaxUrl,
                    method: 'POST',
                    data: {
                        action: 'ali_seo_bar_title',
                        nonce: aliSeoBar.nonce,
                        days: 30,
                        url: pageUrl
                    }
                }).done(function (res) {
                    if ( res && res.success && res.data && res.data.title ) {
                        $adminBarLink.html(res.data.title);
                        $adminBarNode.attr('data-ali-seo-loaded', '1').addClass('ali-seo-bar-loaded');
                    } else {
                        $adminBarLink.html(originalHtml);
                    }
                }).fail(function () {
                    $adminBarLink.html(originalHtml);
                }).always(function () {
                    $adminBarLink.removeClass('ali-seo-bar-loading');
                });
            });
        }

        if ($floatingPanel.length) {
            var $trigger = $('#ali-seo-panel-trigger');
            var $close   = $('#ali-seo-panel-close');
            var $dataContainer = $('#ali-panel-data-container');
            var $loader = $('.ali-panel-loader');

            $trigger.on('click', function() {
                $floatingPanel.removeClass('ali-seo-panel-closed').addClass('ali-seo-panel-open');
                loadPanelData(30);
            });

            $close.on('click', function() {
                $floatingPanel.removeClass('ali-seo-panel-open').addClass('ali-seo-panel-closed');
                hidePopup();
            });

            function loadPanelData(days) {
                $loader.show(); $dataContainer.css('opacity', '0.5');
                var cleanUrl = window.location.origin + window.location.pathname;
                $.ajax({
                    url: aliSeoBar.ajaxUrl,
                    method: 'POST',
                    data: { action: 'ali_seo_bar_data', nonce: aliSeoBar.nonce, days: days, url: cleanUrl },
                    success: function (res) {
                        $loader.hide(); $dataContainer.css('opacity', '1');
                        if (res.success) {
                            $dataContainer.html(res.data.metrics);
                            $dataContainer.append('<div class="ali-bar-chart-wrap" style="margin-top:15px;"><div id="ali-bar-chart">' + res.data.chart + '</div></div>');
                        }
                    }
                });
            }

            // --- ПЕРЕТАСКИВАНИЕ ---
            function makeDraggable(el) {
                var $el = $(el); var $header = $el.find(".ali-popup-header");
                var dragging = false; var startX, startY, startLeft, startTop;
                $header.on('mousedown', function(e) {
                    if ($(e.target).is('button') || $(e.target).closest('button').length) return;
                    dragging = true; $el.addClass('dragging');
                    startX = e.clientX; startY = e.clientY;
                    startLeft = parseInt($el.css('left'), 10) || 0; startTop  = parseInt($el.css('top'), 10) || 0;
                    $(document).on('mousemove.ali_drag', function(e) { if (!dragging) return; $el.css({ left: startLeft + (e.clientX - startX), top: startTop + (e.clientY - startY) }); });
                    $(document).on('mouseup.ali_drag', function() { dragging = false; $el.removeClass('dragging'); $(document).off('.ali_drag'); });
                    return false;
                });
            }
            if ($keywordsPopup.length) makeDraggable($keywordsPopup[0]);

            // --- КЛЮЧЕВЫЕ СЛОВА (GOOGLE) ---
            $floatingPanel.on('click', '#ali-btn-keywords', function() {
                showPopup('🔑 Поисковые запросы (Google)', true);
                var $kwList = $('#ali-keywords-list');
                $('.ali-popup-loader').show(); $kwList.empty();
                $.ajax({
                    url: aliSeoBar.ajaxUrl,
                    method: 'POST',
                    data: { action: 'ali_seo_page_keywords', nonce: aliSeoBar.nonce, url: window.location.href.split('?')[0] },
                    success: function(res) {
                        $('.ali-popup-loader').hide();
                        if (res.success && res.data.google.length) {
                            currentKeywords = res.data.google;
                            renderKeywordsTable(currentKeywords);
                        } else { $kwList.html('<div style="text-align:center; padding:20px; color:#999;">Нет данных в GSC</div>'); }
                    }
                });
            });

            // --- ДАННЫЕ ЯНДЕКСА ---
            $floatingPanel.on('click', '#ali-btn-yandex', function() {
                showPopup('🔴 Яндекс Аналитика', true);
                var $kwList = $('#ali-keywords-list');
                $('.ali-popup-loader').show(); $kwList.empty();
                $.ajax({
                    url: aliSeoBar.ajaxUrl,
                    method: 'POST',
                    data: { action: 'ali_seo_yandex_page_data', nonce: aliSeoBar.nonce, url: window.location.href.split('?')[0] },
                    success: function(res) {
                        $('.ali-popup-loader').hide();
                        if (res.success) {
                            $kwList.html('<div class="ali-yandex-result">' + res.data.html + '</div>');
                        } else { $kwList.html('<div style="color:red; padding:20px;">Ошибка Яндекса: ' + res.data + '</div>'); }
                    }
                });
            });
            $floatingPanel.on('click', '#ali-btn-scraper', function() {
                showPopup('🔬 AI Аудит страницы', true);

                var $kwList = $('#ali-keywords-list');
                $('.ali-popup-loader').hide();

                // Показываем 4 кнопки выбора типа страницы
                $kwList.html(
                    '<div class="ali-type-chooser">' +
                    '<div class="ali-type-selector">' +
                    '<button class="ali-type-btn" data-mode="article">📄<span>Статья</span></button>' +
                    '<button class="ali-type-btn" data-mode="Q&A">💬<span>Форум / Q&A</span></button>' +
                    '<button class="ali-type-btn" data-mode="store">🛍<span>Магазин</span></button>' +
                    '<button class="ali-type-btn" data-mode="hub">📂<span>Рубрика</span></button>' +
                    '</div>' +
                    '<p class="ali-type-hint">Выберите тип страницы для запуска AI-аудита</p>' +
                    '</div>'
                );

                var analyzeContent = function(keywords, mode) {
                    $kwList.html('<div class="ali-popup-loader">🔬 Анализирую страницу [' + mode.toUpperCase() + ']<br><small>Это занимает 15–60 сек...</small></div>');

                    var content = '';
                    var $contentArea = $('.entry-content, .post-content, article, #content').first();
                    if (!$contentArea.length) $contentArea = $('body');

                    var $clone = $contentArea.clone();
                    $clone.find('#ali-seo-floating-panel, #ali-seo-keywords-popup, script, style').remove();
                    $clone.find('h1, h2, h3, p, li').each(function() {
                        var text = $(this).text().trim();
                        if (text.length > 5) content += text + '\n';
                    });

                    $.ajax({
                        url: aliSeoBar.ajaxUrl,
                        method: 'POST',
                        data: {
                            action: 'ali_seo_analyze_content',
                            nonce: aliSeoBar.chatNonce,
                            content: content.substring(0, 8000),
                            keywords: keywords,
                            mode: mode
                        },
                        success: function(res) {
                            if (res.success) {
                                $kwList.html('<div class="ali-ai-result">' + renderMarkdown(res.data.analysis) + '</div>');

                                // Добавляем кнопку "Обсудить в чате"
                                var $chatBtn = $('<button class="ali-action-btn" style="margin-top:15px; width:100%; background:#2c3e50; color:#fff; border:none;">💡 Обсудить рекомендации в чате</button>');
                                $chatBtn.on('click', function() {
                                    var auditData = {
                                        url: window.location.href.split('?')[0],
                                        analysis: res.data.analysis,
                                        content: content, // Передаем скрейпленный контент страницы
                                        timestamp: Date.now()
                                    };
                                    sessionStorage.setItem('ali_seo_audit_data', JSON.stringify(auditData));
                                    window.open(aliSeoBar.ajaxUrl.replace('admin-ajax.php', 'admin.php?page=ali-seo-chat'), '_blank');
                                });
                                $kwList.append($chatBtn);
                            } else {
                                $kwList.html('<div style="color:red; padding:10px;">Ошибка AI: ' + res.data + '</div>');
                            }
                        },
                        error: function() {
                            $kwList.html('<div style="color:red; padding:10px;">Ошибка: сервер не ответил. Проверьте таймауты PHP.</div>');
                        }
                    });
                };

                var loadKeywordsAndAnalyze = function(mode) {
                    $kwList.html('<div class="ali-popup-loader">🔑 Получаю ключевые слова из GSC...</div>');
                    $.ajax({
                        url: aliSeoBar.ajaxUrl,
                        method: 'POST',
                        data: { action: 'ali_seo_page_keywords', nonce: aliSeoBar.nonce, url: window.location.origin + window.location.pathname },
                        success: function(res) {
                            if (res.success && res.data.google.length) {
                                currentKeywords = res.data.google;
                                analyzeContent(currentKeywords, mode);
                            } else {
                                analyzeContent([], mode);
                            }
                        },
                        error: function() { analyzeContent([], mode); }
                    });
                };

                // Хендлер кнопок выбора типа страницы
                $(document).off('click', '.ali-type-btn').on('click', '.ali-type-btn', function(e) {
                    e.preventDefault();
                    $('.ali-type-btn').removeClass('active');
                    $(this).addClass('active');
                    var mode = $(this).data('mode');
                    if (currentKeywords && currentKeywords.length > 0) {
                        analyzeContent(currentKeywords, mode);
                    } else {
                        loadKeywordsAndAnalyze(mode);
                    }
                });
            });

            function showPopup(title, showCopy) {
                $keywordsPopup.addClass('ali-popup-visible');
                var headerHtml = '<div class="ali-popup-title-wrap"><span class="ali-popup-title">' + title + '</span>';
                if (showCopy) headerHtml += '<button class="ali-btn-copy" id="ali-btn-copy-data">📋 Копировать</button>';
                headerHtml += '</div><button type="button" class="ali-popup-close">&times;</button>';
                $keywordsPopup.find('.ali-popup-header').html(headerHtml);
            }

            function hidePopup() { $keywordsPopup.removeClass('ali-popup-visible'); }
            $keywordsPopup.on('click', '.ali-popup-close', function() { hidePopup(); });

            function renderKeywordsTable(data) {
                var html = '<table class="ali-keywords-table"><thead><tr><th data-sort="query">Запрос</th><th data-sort="clicks">Кл.</th><th data-sort="impressions">Пок.</th><th data-sort="ctr">CTR</th><th data-sort="pos">Поз.</th></tr></thead><tbody>';
                data.forEach(function(item) {
                    html += '<tr><td class="ali-kw-query">' + item.query + '</td><td class="ali-kw-num">' + item.clicks + '</td><td class="ali-kw-num">' + item.impressions + '</td><td class="ali-kw-num ali-kw-ctr">' + item.ctr + '%</td><td class="ali-kw-num">' + item.pos + '</td></tr>';
                });
                html += '</tbody></table>';
                $('#ali-keywords-list').html(html);
            }

            $keywordsPopup.on('click', 'th', function() {
                var field = $(this).data('sort'); var order = $(this).data('order') === 'asc' ? 'desc' : 'asc'; $(this).data('order', order);
                currentKeywords.sort(function(a, b) { var valA = a[field], valB = b[field]; if (typeof valA === 'string') return order === 'asc' ? valA.localeCompare(valB) : valB.localeCompare(valA); return order === 'asc' ? valA - valB : valB - valA; });
                renderKeywordsTable(currentKeywords);
            });

            $keywordsPopup.on('click', '#ali-btn-copy-data', function() {
                var text = ""; 
                var $aiRes = $('.ali-ai-result, .ali-yandex-result');
                
                if ($aiRes.length) { 
                    // Явный сбор строк для сохранения структуры в блокноте
                    var lines = [];
                    $aiRes.find('h3, .ali-ai-task, p, li, br').each(function() {
                        var $el = $(this);
                        var t = $el.text().trim();
                        
                        // Если это задача, восстанавливаем [ ] или [x]
                        if ($el.hasClass('ali-ai-task')) {
                            var prefix = $el.hasClass('task-done') ? '[x] ' : '[ ] ';
                            t = prefix + t;
                        }
                        
                        if (t) {
                            if ($el.is('h3')) lines.push(""); // Отступ перед заголовком
                            lines.push(t);
                        }
                    });
                    text = lines.join('\n').trim();
                } else {
                    // Форматируем как красивую псевдо-таблицу с выравниванием для блокнота
                    var maxLen = 6; // Длина слова "Запрос"
                    currentKeywords.forEach(function(k) { if (k.query.length > maxLen) maxLen = k.query.length; });
                    
                    // Функция для дополнения пробелами
                    var pad = function(s, n) { s = String(s); while (s.length < n) s += " "; return s; };

                    text = "| " + pad("Запрос", maxLen) + " | Клики | Показы | CTR    | Поз. |\n";
                    text += "|-" + "-".repeat(maxLen) + "-|-------|--------|--------|------|\n";
                    currentKeywords.forEach(function(k) { 
                        text += "| " + pad(k.query, maxLen) + " | " + pad(k.clicks, 5) + " | " + pad(k.impressions, 6) + " | " + pad(k.ctr + "%", 6) + " | " + pad(k.pos, 4) + " |\n"; 
                    });
                }
                
                navigator.clipboard.writeText(text).then(function() { 
                    $('#ali-btn-copy-data').text('✅ Скопировано!'); 
                    setTimeout(function() { $('#ali-btn-copy-data').html('📋 Копировать'); }, 2000); 
                });
            });

            $floatingPanel.on('click', '.ali-bar-period-btn', function(e) { e.preventDefault(); $(this).addClass('active').siblings().removeClass('active'); loadPanelData($(this).data('days')); });

            function renderMarkdown(text) {
                if (!text) return "";
                var lines = text.split('\n'); var html = "";
                lines.forEach(function(line) {
                    var l = line.trim(); if (!l) return;
                    if (l.startsWith('#')) { html += '<h3 style="color:#2271b1; margin:15px 0 8px; font-size:14px; border-bottom:1px solid #eee; font-weight:bold;">' + l.replace(/^#+\s+/, '') + '</h3>'; } 
                    else if (l.startsWith('[ ]') || l.startsWith('[]')) { html += '<div class="ali-ai-task"><span class="ali-cb"></span>' + l.replace(/^\[\s*\]\s+/, '').replace(/\*\*(.*?)\*\*/g, '<strong>$1</strong>') + '</div>'; }
                    else if (l.startsWith('[x]') || l.startsWith('[X]')) { html += '<div class="ali-ai-task task-done"><span class="ali-cb cb-done">✓</span>' + l.replace(/^\[[xX]\]\s+/, '').replace(/\*\*(.*?)\*\*/g, '<strong>$1</strong>') + '</div>'; }
                    else {
                        var lineHtml = l.replace(/\*\*(.*?)\*\*/g, '<strong>$1</strong>');
                        if (l.startsWith('-') || l.startsWith('*')) { html += '<li style="margin-left:15px; margin-bottom:4px;">' + lineHtml.replace(/^[-*]\s+/, '') + '</li>'; } 
                        else { html += '<p style="margin:5px 0;">' + lineHtml + '</p>'; }
                    }
                });
                return html;
            }
        }
    });

})(jQuery);
