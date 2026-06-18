jQuery(document).ready(function($) {
    var $chatWidget = $('#koshvayra-chat-widget');

    if (!$chatWidget.length) {
        return;
    }

    var $chatPanel = $('#koshvayra-chat-panel');
    var $chatLauncher = $('#koshvayra-chat-launcher');
    var $chatClose = $('#koshvayra-chat-close');
    var $chatMenuToggle = $('#koshvayra-chat-menu-toggle');
    var $chatMenu = $('#koshvayra-chat-menu');
    var $chatMessages = $('#koshvayra-chat-messages');
    var $chatInput = $('#koshvayra-chat-input');
    var $chatAttachBtn = $('#koshvayra-chat-attach');
    var $chatSendBtn = $('#koshvayra-chat-send');
    var $chatSearch = $('#koshvayra-chat-search');
    var $chatTabs = $('.koshvayra-tab');
    var $chatViews = $('.koshvayra-chat-view');
    var $quickActions = $('#koshvayra-quick-actions');
    var $helpList = $('#koshvayra-help-list');
    var $attachPanel = $('#koshvayra-attach-panel');
    var $attachActions = $('#koshvayra-attach-actions');
    var $attachTitle = $('.koshvayra-attach-title');
    var $chatDay = $('.koshvayra-chat-day');
    var $chatTitle = $('.koshvayra-chat-title');
    var $chatStatus = $('.koshvayra-chat-status');
    var isChatOpen = false;
    var isSending = false;
    var isInternalNavigation = false;
    var activeTab = 'chat';
    var searchTimer = null;
    var searchRequest = null;
    var configRefreshPromise = null;

    $chatSearch.attr('placeholder', getLocalized('search_placeholder', 'Search for help topics...'));
    $chatInput.attr('placeholder', getLocalized('input_placeholder', 'Type a message...'));
    $chatDay.text(getLocalized('today_label', 'Today'));
    $chatTitle.text(getLocalized('assistant_name', 'Koshvayra'));
    $chatStatus.text(getLocalized('assistant_status', 'Online now'));
    $attachTitle.text(getLocalized('composer_title', 'Message Shortcuts'));

    clearLegacyHistory();
    var conversationHistory = loadHistory();

    renderQuickActions();
    renderHelpTopics();
    renderComposerActions();
    renderConversation();
    resizeInput();
    bindAutoClearOnLeave();

    $chatLauncher.on('click', function() {
        toggleChat(!isChatOpen);
    });

    $chatClose.on('click', function() {
        toggleChat(false);
    });

    $chatMenuToggle.on('click', function(e) {
        e.preventDefault();
        e.stopPropagation();
        setAttachOpen(false);
        setMenuOpen($chatMenu.attr('hidden'));
    });

    $chatTabs.on('click', function() {
        switchTab($(this).data('tab'));
    });

    $chatInput.on('keydown', function(e) {
        if (e.which === 13 && !e.shiftKey) {
            e.preventDefault();
            sendMessage();
        }
    });

    $chatSendBtn.on('click', function() {
        sendMessage();
    });

    $chatInput.on('input', function() {
        resizeInput();
    });

    $chatSearch.on('input', function() {
        filterCollections($(this).val());
        scheduleSiteSearch($(this).val());
    });

    $chatAttachBtn.on('click', function(e) {
        e.preventDefault();
        e.stopPropagation();
        setMenuOpen(false);
        setAttachOpen($attachPanel.attr('hidden'));
    });

    $chatMenu.on('click', '.koshvayra-action-item', function() {
        var action = String($(this).data('action') || '');
        handleMenuAction(action);
    });

    $attachActions.on('click', '.koshvayra-attach-action', function() {
        var prompt = String($(this).data('prompt') || '');

        if (!prompt) {
            return;
        }

        setAttachOpen(false);
        applyPrompt(prompt, false);
    });

    $quickActions.on('click', '.koshvayra-quick-action', function() {
        var prompt = String($(this).data('prompt') || '');

        if (!prompt) {
            return;
        }

        applyPrompt(prompt, false);
    });

    $helpList.on('click', '.koshvayra-help-topic', function() {
        var prompt = String($(this).data('prompt') || '');

        if (!prompt) {
            return;
        }

        applyPrompt(prompt, false);
    });

    $(document).on('keydown', function(e) {
        if ('Escape' === e.key && isChatOpen) {
            setMenuOpen(false);
            setAttachOpen(false);
            toggleChat(false);
        }
    });

    $(document).on('click', function(e) {
        if ($chatMenu.length && !$chatMenu.is(e.target) && $chatMenu.has(e.target).length === 0 && !$chatMenuToggle.is(e.target) && $chatMenuToggle.has(e.target).length === 0) {
            setMenuOpen(false);
        }

        if ($attachPanel.length && !$attachPanel.is(e.target) && $attachPanel.has(e.target).length === 0 && !$chatAttachBtn.is(e.target) && $chatAttachBtn.has(e.target).length === 0) {
            setAttachOpen(false);
        }
    });

    function toggleChat(open) {
        isChatOpen = open;
        $chatWidget.toggleClass('is-open', open);
        $chatPanel.attr('aria-hidden', open ? 'false' : 'true');
        $chatLauncher
            .attr('aria-expanded', open ? 'true' : 'false')
            .attr('aria-label', open ? getLocalized('close_label', 'Close chat assistant') : getLocalized('open_label', 'Open chat assistant'));

        if (!open) {
            setMenuOpen(false);
            setAttachOpen(false);
        }

        if (open) {
            window.setTimeout(function() {
                focusInput();
                scrollToBottom();
            }, 160);
        }
    }

    function setMenuOpen(open) {
        var isOpen = !!open;
        $chatMenu.attr('hidden', !isOpen);
        $chatMenuToggle.attr('aria-expanded', isOpen ? 'true' : 'false');
    }

    function setAttachOpen(open) {
        var isOpen = !!open;
        $attachPanel.attr('hidden', !isOpen);
        $chatAttachBtn.attr('aria-expanded', isOpen ? 'true' : 'false');
    }

    function switchTab(tab) {
        if (tab !== 'chat' && tab !== 'help') {
            return;
        }

        activeTab = tab;

        $chatTabs.each(function() {
            var $tab = $(this);
            var isSelected = String($tab.data('tab')) === tab;
            $tab.toggleClass('is-active', isSelected);
            $tab.attr('aria-selected', isSelected ? 'true' : 'false');
        });

        $chatViews.each(function() {
            var $view = $(this);
            var isActive = String($view.data('view')) === tab;
            $view.toggleClass('is-active', isActive);
        });

        if ('chat' === tab) {
            scrollToBottom();
        }
    }

    function appendMessage(text, senderClass, persist, timestamp, sources) {
        var role = senderClass === 'user' ? 'user' : 'assistant';
        var displayTime = normalizeTimestamp(timestamp);
        var sourcesHtml = renderSourcesHtml(sources);
        var messageHtml =
            '<div class="koshvayra-chat-row ' + senderClass + '">' +
                getAvatarHtml(senderClass) +
                '<div class="koshvayra-chat-stack">' +
                    '<div class="koshvayra-chat-message ' + senderClass + '">' + formatMessage(text) + '</div>' +
                    sourcesHtml +
                    '<div class="koshvayra-chat-meta">' +
                        '<span class="koshvayra-chat-time">' + escapeHtml(displayTime) + '</span>' +
                        (senderClass === 'user' ? '<span class="koshvayra-chat-check" aria-hidden="true">&#10003;&#10003;</span>' : '') +
                    '</div>' +
                '</div>' +
            '</div>';

        $chatMessages.append(messageHtml);

        if (persist) {
            conversationHistory.push({
                role: role,
                content: String(text || ''),
                time: displayTime
            });
            trimHistory();
            saveHistory();
        }

        scrollToBottom();
    }

    function renderSourcesHtml(sources) {
        if (!Array.isArray(sources) || !sources.length) {
            return '';
        }

        var items = sources
            .filter(function(source) {
                return source && source.title && source.url;
            })
            .slice(0, 4)
            .map(function(source) {
                var url = sanitizeUrl(source.url);

                if (url === '#') {
                    return '';
                }

                return '<a href="' + escapeHtml(url) + '" target="_blank" rel="noopener noreferrer">' + escapeHtml(source.title) + '</a>';
            })
            .filter(Boolean)
            .join('');

        if (!items) {
            return '';
        }

        return '<div class="koshvayra-chat-sources"><span>Sources</span>' + items + '</div>';
    }

    function renderConversation() {
        $chatMessages.empty();

        if (!conversationHistory.length) {
            appendMessage(getLocalized('welcome_message', 'Hello! I am Koshvayra. Ask me anything about this website.'), 'bot', false);
            return;
        }

        conversationHistory.forEach(function(message) {
            appendMessage(
                message.content,
                message.role === 'user' ? 'user' : 'bot',
                false,
                message.time
            );
        });
    }

    function renderQuickActions() {
        var quickActions = normalizeTextList(koshvayraData.quick_actions, ['Explore this website', 'Show contact options']);

        $quickActions.empty();

        quickActions.forEach(function(label) {
            var prompt = label;
            var buttonHtml =
                '<button type="button" class="koshvayra-quick-action" data-prompt="' + escapeHtml(prompt) + '">' +
                    escapeHtml(label) +
                '</button>';
            $quickActions.append(buttonHtml);
        });

        if (koshvayraData.lead_capture_enabled) {
            $quickActions.append(
                '<button type="button" class="koshvayra-quick-action" data-prompt="' + escapeHtml(getLocalized('lead_prompt', 'Leave your name, email, and what you need.')) + '">' +
                    'Contact request' +
                '</button>'
            );
        }
    }

    function renderHelpTopics() {
        var helpTopics = normalizeTextList(koshvayraData.help_topics, [
            'How do I contact support?',
            'What services does this website offer?',
            'How can I book a consultation?',
            'Can you summarize your pricing options?',
            'Where can I find the latest updates?'
        ]);

        $helpList.empty();

        helpTopics.forEach(function(topic) {
            var topicHtml =
                '<button type="button" class="koshvayra-help-topic" data-prompt="' + escapeHtml(topic) + '">' +
                    '<span class="koshvayra-help-topic-title">' + escapeHtml(topic) + '</span>' +
                    '<span class="koshvayra-help-topic-hint">Tap to ask in chat</span>' +
                '</button>';
            $helpList.append(topicHtml);
        });
    }

    function renderComposerActions() {
        var composerActions = normalizeTextList(koshvayraData.composer_actions, [
            'Summarize this page',
            'Show contact options',
            'Explain your services',
            'Share the latest updates'
        ]);

        $attachActions.empty();

        composerActions.forEach(function(label) {
            var actionHtml =
                '<button type="button" class="koshvayra-attach-action" data-prompt="' + escapeHtml(label) + '">' +
                    escapeHtml(label) +
                '</button>';
            $attachActions.append(actionHtml);
        });
    }

    function scheduleSiteSearch(rawQuery) {
        window.clearTimeout(searchTimer);

        if (!koshvayraData.search_results_enabled || !koshvayraData.rest_search_url) {
            return;
        }

        var query = String(rawQuery || '').trim();

        if (query.length < 3) {
            $helpList.find('.koshvayra-site-search-results').remove();
            return;
        }

        searchTimer = window.setTimeout(function() {
            runSiteSearch(query);
        }, 350);
    }

    function runSiteSearch(query) {
        if (searchRequest && searchRequest.readyState !== 4) {
            searchRequest.abort();
        }

        searchRequest = $.ajax({
            url: koshvayraData.rest_search_url,
            type: 'GET',
            dataType: 'json',
            data: {
                q: query
            },
            headers: {
                'X-Koshvayra-Nonce': getRequestNonce()
            },
            success: function(response) {
                if (response && response.success && response.data && Array.isArray(response.data.results)) {
                    renderSiteSearchResults(response.data.results, query);
                }
            },
            error: function(xhr) {
                if (isInvalidNonceError(xhr)) {
                    refreshRuntimeConfig().done(function() {
                        runSiteSearch(query);
                    });
                }
            }
        });
    }

    function renderSiteSearchResults(results, query) {
        $helpList.find('.koshvayra-site-search-results').remove();

        if (!results.length) {
            return;
        }

        var html = '<div class="koshvayra-site-search-results"><div class="koshvayra-site-search-title">Website matches</div>';

        results.slice(0, 5).forEach(function(result) {
            var title = result.title || 'Untitled';
            var snippet = result.snippet || '';
            var prompt = 'Tell me about ' + title;

            html +=
                '<button type="button" class="koshvayra-help-topic koshvayra-site-result" data-prompt="' + escapeHtml(prompt) + '">' +
                    '<span class="koshvayra-help-topic-title">' + escapeHtml(title) + '</span>' +
                    (snippet ? '<span class="koshvayra-help-topic-hint">' + escapeHtml(snippet) + '</span>' : '') +
                '</button>';
        });

        html += '</div>';
        $helpList.prepend(html);

        if (query !== '') {
            switchTab('help');
        }
    }

    function applyPrompt(prompt, sendImmediately) {
        switchTab('chat');
        setMenuOpen(false);
        $chatInput.val(prompt);
        resizeInput();
        focusInput();

        if (sendImmediately) {
            sendMessage();
        }
    }

    function clearConversation() {
        conversationHistory = [];
        saveHistory();
        renderConversation();
    }

    function handleMenuAction(action) {
        setMenuOpen(false);

        if (action === 'open-help') {
            switchTab('help');
            return;
        }

        if (action === 'clear-chat') {
            clearConversation();
            return;
        }

        if (action === 'close-chat') {
            toggleChat(false);
        }
    }

    function filterCollections(rawQuery) {
        var query = String(rawQuery || '').toLowerCase().trim();
        var anyQuickVisible = false;
        var anyHelpVisible = false;

        $quickActions.find('.koshvayra-quick-action').each(function() {
            var $item = $(this);
            var text = $item.text().toLowerCase();
            var prompt = String($item.data('prompt') || '').toLowerCase();
            var isVisible = query === '' || text.indexOf(query) > -1 || prompt.indexOf(query) > -1;
            anyQuickVisible = anyQuickVisible || isVisible;
            $item.toggle(isVisible);
        });

        $helpList.find('.koshvayra-help-topic').each(function() {
            var $item = $(this);
            var text = $item.text().toLowerCase();
            var prompt = String($item.data('prompt') || '').toLowerCase();
            var isVisible = query === '' || text.indexOf(query) > -1 || prompt.indexOf(query) > -1;
            anyHelpVisible = anyHelpVisible || isVisible;
            $item.toggle(isVisible);
        });

        ensureEmptyState($quickActions, anyQuickVisible, 'No quick actions match your search.');
        ensureEmptyState($helpList, anyHelpVisible, 'No help topics match your search.');

        if (query !== '' && activeTab === 'chat' && anyHelpVisible) {
            switchTab('help');
        }
    }

    function ensureEmptyState($container, hasVisibleItems, message) {
        var $empty = $container.find('.koshvayra-empty-state');

        if (hasVisibleItems) {
            $empty.remove();
            return;
        }

        if (!$empty.length) {
            $container.append('<p class="koshvayra-empty-state">' + escapeHtml(message) + '</p>');
        }
    }

    function showTyping() {
        var typingId = 'koshvayra-typing-' + Date.now();
        var typingHtml =
            '<div class="koshvayra-chat-row bot koshvayra-typing-row" id="' + typingId + '">' +
                getAvatarHtml('bot') +
                '<div class="koshvayra-chat-stack">' +
                    '<div class="koshvayra-chat-message bot koshvayra-typing-indicator" aria-label="' + escapeHtml(getLocalized('typing_label', 'Assistant is typing')) + '">' +
                        '<span></span><span></span><span></span>' +
                    '</div>' +
                '</div>' +
            '</div>';

        $chatMessages.append(typingHtml);
        scrollToBottom();

        return typingId;
    }

    function scrollToBottom() {
        if (!$chatMessages.length) {
            return;
        }

        $chatMessages.scrollTop($chatMessages[0].scrollHeight);
    }

    function formatMessage(text) {
        return escapeHtml(text).replace(/\n/g, '<br />');
    }

    function escapeHtml(unsafe) {
        return String(unsafe || '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    function getAvatarHtml(senderClass) {
        var avatarUrl = sanitizeUrl(senderClass === 'user' ? koshvayraData.user_avatar_url : koshvayraData.bot_avatar_url);
        var label = senderClass === 'user' ? 'You' : 'K';

        if (avatarUrl !== '#') {
            return '<span class="koshvayra-chat-avatar ' + senderClass + '" aria-hidden="true"><img src="' + escapeHtml(avatarUrl) + '" alt="" /></span>';
        }

        return '<span class="koshvayra-chat-avatar ' + senderClass + '" aria-hidden="true">' + label + '</span>';
    }

    function sanitizeUrl(url) {
        if (!url || url === '#') {
            return '#';
        }

        try {
            var parsedUrl = new URL(url, window.location.href);

            if (parsedUrl.protocol === 'http:' || parsedUrl.protocol === 'https:') {
                return parsedUrl.href;
            }
        } catch (e) {}

        return '#';
    }

    function loadHistory() {
        try {
            var raw = window.sessionStorage.getItem(koshvayraData.session_key);
            var parsed = raw ? JSON.parse(raw) : [];

            if (!Array.isArray(parsed)) {
                return [];
            }

            return parsed
                .filter(function(message) {
                    return message && (message.role === 'user' || message.role === 'assistant' || message.role === 'bot') && message.content;
                })
                .map(function(message) {
                    return {
                        role: message.role === 'bot' ? 'assistant' : message.role,
                        content: String(message.content).slice(0, 1000),
                        time: normalizeTimestamp(message.time)
                    };
                })
                .slice(-20);
        } catch (e) {
            return [];
        }
    }

    function clearLegacyHistory() {
        try {
            var legacyKeys = koshvayraData.legacy_history_keys || [];

            if (koshvayraData.legacy_history_key) {
                legacyKeys.push(koshvayraData.legacy_history_key);
            }

            legacyKeys.forEach(function(key) {
                if (key) {
                    window.localStorage.removeItem(key);
                    window.sessionStorage.removeItem(key);
                }
            });
        } catch (e) {}
    }

    function bindAutoClearOnLeave() {
        $(document).on('click', 'a[href]', function() {
            try {
                var nextUrl = new URL(this.href, window.location.href);
                isInternalNavigation = nextUrl.origin === window.location.origin;
            } catch (e) {
                isInternalNavigation = false;
            }

            window.setTimeout(function() {
                isInternalNavigation = false;
            }, 2000);
        });

        window.addEventListener('pagehide', function() {
            if (!isInternalNavigation) {
                try {
                    window.sessionStorage.removeItem(koshvayraData.session_key);
                } catch (e) {}
            }

            isInternalNavigation = false;
        });
    }

    function saveHistory() {
        try {
            window.sessionStorage.setItem(koshvayraData.session_key, JSON.stringify(conversationHistory));
        } catch (e) {}
    }

    function trimHistory() {
        conversationHistory = conversationHistory.slice(-20);
    }

    function getHistoryForApi() {
        return conversationHistory.slice(-10).map(function(message) {
            return {
                role: message.role,
                content: message.content
            };
        });
    }

    function resizeInput() {
        $chatInput.css('height', 'auto');
        $chatInput.css('height', Math.min($chatInput[0].scrollHeight, 120) + 'px');
    }

    function focusInput() {
        if ($chatInput.length) {
            $chatInput.trigger('focus');
        }
    }

    function normalizeTimestamp(value) {
        var time = String(value || '').trim();

        if (time) {
            return time;
        }

        return new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
    }

    function normalizeTextList(value, fallback) {
        var source = Array.isArray(value) ? value : fallback;

        return source
            .map(function(item) {
                return String(item || '').trim();
            })
            .filter(function(item, index, array) {
                return item !== '' && array.indexOf(item) === index;
            });
    }

    function getLocalized(key, fallback) {
        return koshvayraData && typeof koshvayraData[key] !== 'undefined' && koshvayraData[key] !== ''
            ? String(koshvayraData[key])
            : fallback;
    }

    function sendMessage() {
        if (isSending) {
            return;
        }

        var question = $chatInput.val().trim();

        if (question === '') {
            return;
        }

        switchTab('chat');

        var historyForApi = getHistoryForApi();
        appendMessage(question, 'user', true);

        $chatInput.val('');
        resizeInput();
        $chatInput.prop('disabled', true);
        $chatSendBtn.prop('disabled', true);
        isSending = true;

        var typingId = showTyping();
        requestChatResponse(
            question,
            historyForApi,
            function(response) {
                $('#' + typingId).remove();
                var answer = typeof response.data === 'string' ? response.data : response.data.answer;
                var sources = response.data && response.data.sources ? response.data.sources : [];
                appendMessage(answer, 'bot', true, null, sources);
            },
            function(errorPayload) {
                $('#' + typingId).remove();
                appendMessage(getLocalized('error_prefix', 'Error:') + ' ' + getErrorMessage(errorPayload), 'bot', false);
            },
            function() {
                $chatInput.prop('disabled', false);
                $chatSendBtn.prop('disabled', false);
                isSending = false;
                focusInput();
            }
        );
    }

    function requestChatResponse(question, historyForApi, onSuccess, onError, onComplete) {
        var payload = {
            question: question,
            history: historyForApi
        };
        var fallbackAttempted = false;
        var configRefreshAttempted = false;
        var restUrl = String(koshvayraData.rest_chat_url || '').trim();

        function sendAjaxFallback() {
            sendAjaxChatRequest(payload, onSuccess, onError, onComplete);
        }

        function retryAfterConfigRefresh() {
            if (configRefreshAttempted) {
                return false;
            }

            configRefreshAttempted = true;
            refreshRuntimeConfig()
                .done(function() {
                    requestChatResponse(question, historyForApi, onSuccess, onError, onComplete);
                })
                .fail(function() {
                    sendAjaxFallback();
                });

            return true;
        }

        if (!restUrl) {
            sendAjaxFallback();
            return;
        }

        $.ajax({
            url: restUrl,
            type: 'POST',
            dataType: 'json',
            contentType: 'application/json; charset=UTF-8',
            headers: {
                'X-Koshvayra-Nonce': getRequestNonce()
            },
            data: JSON.stringify(payload),
            success: function(response) {
                if (response && response.success) {
                    onSuccess(response);
                    onComplete();
                    return;
                }

                if (!fallbackAttempted) {
                    fallbackAttempted = true;
                    sendAjaxFallback();
                    return;
                }

                onError(response);
                onComplete();
            },
            error: function(xhr) {
                if (isInvalidNonceError(xhr) && retryAfterConfigRefresh()) {
                    return;
                }

                if (!fallbackAttempted && shouldFallbackToAjax(xhr)) {
                    fallbackAttempted = true;
                    sendAjaxFallback();
                    return;
                }

                onError(xhr && xhr.responseJSON ? xhr.responseJSON : null);
                onComplete();
            }
        });
    }

    function sendAjaxChatRequest(payload, onSuccess, onError, onComplete) {
        $.ajax({
            url: koshvayraData.ajax_url,
            type: 'POST',
            dataType: 'json',
            data: {
                action: 'koshvayra_ask',
                nonce: getRequestNonce(),
                question: payload.question,
                history: JSON.stringify(payload.history || [])
            },
            success: function(response) {
                if (response && response.success) {
                    onSuccess(response);
                } else {
                    onError(response);
                }

                onComplete();
            },
            error: function(xhr) {
                if (isInvalidNonceError(xhr) && !payload._ajaxRefreshAttempted) {
                    payload._ajaxRefreshAttempted = true;
                    refreshRuntimeConfig()
                        .done(function() {
                            sendAjaxChatRequest(payload, onSuccess, onError, onComplete);
                        })
                        .fail(function() {
                            onError(xhr && xhr.responseJSON ? xhr.responseJSON : null);
                            onComplete();
                        });
                    return;
                }

                onError(xhr && xhr.responseJSON ? xhr.responseJSON : null);
                onComplete();
            }
        });
    }

    function shouldFallbackToAjax(xhr) {
        var status = xhr && typeof xhr.status === 'number' ? xhr.status : 0;

        if (status === 0 || status === 404 || status === 405) {
            return true;
        }

        if (status === 500 && (!xhr || !xhr.responseJSON)) {
            return true;
        }

        return false;
    }

    function getRequestNonce() {
        if (koshvayraData && koshvayraData.rest_nonce) {
            return String(koshvayraData.rest_nonce);
        }

        return String((koshvayraData && koshvayraData.nonce) || '');
    }

    function isInvalidNonceError(xhr) {
        var status = xhr && typeof xhr.status === 'number' ? xhr.status : 0;
        var response = xhr && xhr.responseJSON ? xhr.responseJSON : null;
        var code = response && response.code ? String(response.code) : '';
        var message = response && response.message ? String(response.message) : '';
        var data = response && response.data ? String(response.data) : '';

        return status === 403 && (
            code === 'koshvayra_invalid_nonce' ||
            message.toLowerCase().indexOf('security token') > -1 ||
            data.toLowerCase().indexOf('security token') > -1
        );
    }

    function refreshRuntimeConfig() {
        if (configRefreshPromise) {
            return configRefreshPromise;
        }

        var configUrl = String(koshvayraData.rest_config_url || '').trim();
        var deferred = $.Deferred();

        if (!configUrl) {
            deferred.reject();
            return deferred.promise();
        }

        configRefreshPromise = $.ajax({
            url: configUrl,
            type: 'GET',
            dataType: 'json',
            cache: false
        })
            .done(function(response) {
                if (!response || !response.success || !response.data) {
                    deferred.reject();
                    return;
                }

                ['nonce', 'rest_nonce', 'rest_chat_url', 'rest_search_url'].forEach(function(key) {
                    if (response.data[key]) {
                        koshvayraData[key] = response.data[key];
                    }
                });

                deferred.resolve(response);
            })
            .fail(function() {
                deferred.reject();
            })
            .always(function() {
                configRefreshPromise = null;
            });

        return deferred.promise();
    }

    function getErrorMessage(response) {
        if (response && typeof response.data === 'string') {
            return response.data;
        }

        if (response && response.message) {
            return response.message;
        }

        if (response && response.data && response.data.message) {
            return response.data.message;
        }

        return getLocalized('generic_error', 'An error occurred while connecting to the server.');
    }
});
