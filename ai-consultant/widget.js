/**
 * widget.js — AI Consultant Widget
 *
 * Lazy-loaded on mrakibulislam.com; creates a self-contained chat interface.
 *
 * Usage: add to index.html before </body>:
 *   <link rel="stylesheet" href="/ai-consultant/widget.css">
 *   <script defer src="/ai-consultant/widget.js"></script>
 *
 * No external dependencies. Pure vanilla JS.
 */

(function() {
  'use strict';

  // apiBase is a RELATIVE path by design: it resolves against whatever
  // domain the widget is actually loaded from, so the same widget.js file
  // works unmodified on both staging.mrakibulislam.com and
  // mrakibulislam.com as long as /ai-consultant/api/ exists at the same
  // relative location under each domain's document root.
  //
  // For a test harness page that needs to point at a DIFFERENT host than
  // the one serving the page (e.g. testing the widget from a plain local
  // HTML file against the staging API), set this BEFORE loading widget.js:
  //   <script>window.MRI_WIDGET_CONFIG = { apiBase: 'https://staging.mrakibulislam.com/ai-consultant/api' };</script>
  //   <script defer src="https://staging.mrakibulislam.com/ai-consultant/widget.js"></script>
  // Normal same-origin deployment needs no override at all.
  const CONFIG = Object.assign({
    apiBase: '/ai-consultant/api',
    maxMessageLength: 1000,
    typingIndicatorMs: 300,
    historyTurns: 10,           // must match ChatService::MAX_HISTORY
    historyItemMaxChars: 4000,  // must match ChatService::MAX_HISTORY_CONTENT
  }, (typeof window !== 'undefined' && window.MRI_WIDGET_CONFIG) || {});

  let widget = {
    isOpen: false,
    isLoading: false,
    consentToStore: false,
    messages: [],
    container: null,
    chatBox: null,
    messagesDiv: null,
    inputField: null,
    sendBtn: null,
    launcherBtn: null,
  };

  /**
   * Initialize the widget on page load
   */
  function init() {
    // Check HTTPS
    if (window.location.protocol !== 'https:' && !window.location.hostname.includes('localhost')) {
      console.warn('AI Consultant widget requires HTTPS');
      return;
    }

    // Consent to server-side storage. OFF unless the visitor ticked the
    // box earlier in this browser tab (kept in sessionStorage only).
    widget.consentToStore = readStoredConsent();

    // Create launcher
    createLauncher();

    // Create hidden chat container
    createChatWindow();

    // Check service health (optional, non-blocking)
    checkHealth();
  }

  /**
   * Consent model (must match backend/lib/ChatService.php):
   * - Unticked (default): message text is not saved on the server. This
   *   tab keeps the conversation in memory and sends the last 10 turns
   *   with each message so the assistant can follow the conversation.
   *   Closing or reloading the page loses it.
   * - Ticked: the server saves the conversation; it is deleted 90 days
   *   after the last message.
   * - Unticking: the server deletes the saved conversation.
   * - Always: messages go to OpenAI; the server keeps an audit log row per
   *   request for 30 days: IP address, PHP session id, action, message length,
   *   consent flag, time. Never message text. Lead emails appear only as a hash.
   */
  function readStoredConsent() {
    try {
      return sessionStorage.getItem('mri_consent_to_store') === 'yes';
    } catch (e) {
      return false;
    }
  }

  function writeStoredConsent(value) {
    try {
      if (value) {
        sessionStorage.setItem('mri_consent_to_store', 'yes');
      } else {
        sessionStorage.removeItem('mri_consent_to_store');
      }
    } catch (e) {
      // sessionStorage unavailable (private mode): consent lasts for this page only
    }
  }

  async function onConsentChange(e) {
    const checked = e.target.checked;
    widget.consentToStore = checked;
    writeStoredConsent(checked);
    if (!checked) {
      try {
        const response = await fetch(CONFIG.apiBase + '/chat.php', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          credentials: 'same-origin',
          body: JSON.stringify({ forget: true }),
        });
        const data = await response.json().catch(() => ({}));
        if (data.success) {
          addSystemMessage('Saving turned off. The saved conversation has been deleted, and new messages will not be saved.');
        } else {
          addErrorMessage('Could not confirm deletion of the stored conversation.');
        }
      } catch (err) {
        addErrorMessage('Could not confirm deletion of the stored conversation.');
      }
    }
  }

  /** Last 10 user/assistant turns from this page, for the no-consent path. */
  function buildClientHistory() {
    return widget.messages
      .filter(m => m.role === 'user' || m.role === 'assistant')
      .slice(-CONFIG.historyTurns)
      .map(m => ({ role: m.role, content: String(m.text).slice(0, CONFIG.historyItemMaxChars) }));
  }

  /**
   * Create the launcher button
   */
  function createLauncher() {
    widget.launcherBtn = document.createElement('button');
    widget.launcherBtn.id = 'mri-launcher';
    widget.launcherBtn.className = 'mri-launcher';
    widget.launcherBtn.setAttribute('aria-label', 'Open AI Consultant chat');
    widget.launcherBtn.setAttribute('title', 'Chat with our consultant');

    widget.launcherBtn.innerHTML = `
      <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
        <path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"></path>
      </svg>
    `;

    widget.launcherBtn.addEventListener('click', toggleChat);
    document.body.appendChild(widget.launcherBtn);
  }

  /**
   * Create the chat window (hidden by default)
   */
  function createChatWindow() {
    // Container
    widget.container = document.createElement('div');
    widget.container.id = 'mri-widget-container';
    widget.container.className = 'mri-widget-container mri-hidden';

    // Chat box
    widget.chatBox = document.createElement('div');
    widget.chatBox.className = 'mri-chat-box';

    // Header
    const header = document.createElement('div');
    header.className = 'mri-chat-header';
    header.innerHTML = `
      <h2>AI Consultant</h2>
      <button class="mri-close-btn" aria-label="Close chat">×</button>
    `;
    header.querySelector('.mri-close-btn').addEventListener('click', closeChat);

    // Messages area
    widget.messagesDiv = document.createElement('div');
    widget.messagesDiv.className = 'mri-messages';

    // Input area
    const inputArea = document.createElement('div');
    inputArea.className = 'mri-input-area';

    widget.inputField = document.createElement('textarea');
    widget.inputField.className = 'mri-input';
    widget.inputField.placeholder = 'Ask about services, pricing, or book a call...';
    widget.inputField.setAttribute('aria-label', 'Message input');
    widget.inputField.addEventListener('keydown', handleInputKeydown);

    widget.sendBtn = document.createElement('button');
    widget.sendBtn.className = 'mri-send-btn';
    widget.sendBtn.setAttribute('aria-label', 'Send message');
    widget.sendBtn.innerHTML = '→';
    widget.sendBtn.addEventListener('click', sendMessage);

    inputArea.appendChild(widget.inputField);
    inputArea.appendChild(widget.sendBtn);

    // Consent to storage: unticked by default, explained before agreeing.
    const consentArea = document.createElement('div');
    consentArea.className = 'mri-consent';
    const consentLabel = document.createElement('label');
    const consentBox = document.createElement('input');
    consentBox.type = 'checkbox';
    consentBox.checked = widget.consentToStore;
    consentBox.addEventListener('change', onConsentChange);
    const consentText = document.createElement('span');
    // Keep the numbers (90 and 30 days) in sync with config['retention']
    // (conversation_days, audit_days) and the privacy table in DEPLOYMENT-HOSTINGER.md.
    consentText.textContent =
      ' Save this conversation on our server. It is deleted 90 days after your last ' +
      'message, or straight away if you untick this box.';
    consentLabel.appendChild(consentBox);
    consentLabel.appendChild(consentText);
    consentArea.appendChild(consentLabel);

    const privacyDetails = document.createElement('details');
    const privacySummary = document.createElement('summary');
    privacySummary.textContent = 'What is recorded?';
    privacyDetails.appendChild(privacySummary);
    [
      'If you tick the box: your messages and the replies are saved so the chat can ' +
        'continue after a reload. If you do not: they are not saved, and the chat is ' +
        'lost when you close the page.',
      'Whether or not you tick it, we keep a security log for 30 days with your IP ' +
        'address, a session identifier, the type of request, the length of your ' +
        'message, whether you ticked the box, and the time. It does not contain the ' +
        'text of your messages.',
      'Your messages are sent to OpenAI to generate the replies.',
      'If you send us your contact details so we can reply, your email address is kept ' +
        'with your enquiry. The security log holds only a one-way hash of it, not the ' +
        'address itself.',
    ].forEach(function (text) {
      const p = document.createElement('p');
      p.textContent = text;
      privacyDetails.appendChild(p);
    });
    consentArea.appendChild(privacyDetails);

    // Welcome message
    addSystemMessage('Hi! I\'m here to help you understand our services and get you started. What can I help with today?');

    widget.chatBox.appendChild(header);
    widget.chatBox.appendChild(widget.messagesDiv);
    widget.chatBox.appendChild(inputArea);
    widget.chatBox.appendChild(consentArea);

    widget.container.appendChild(widget.chatBox);
    document.body.appendChild(widget.container);
  }

  /**
   * Toggle chat window open/closed
   */
  function toggleChat() {
    if (widget.isOpen) {
      closeChat();
    } else {
      openChat();
    }
  }

  /**
   * Open chat window
   */
  function openChat() {
    widget.isOpen = true;
    widget.container.classList.remove('mri-hidden');
    widget.launcherBtn.classList.add('mri-open');
    widget.inputField.focus();
  }

  /**
   * Close chat window
   */
  function closeChat() {
    widget.isOpen = false;
    widget.container.classList.add('mri-hidden');
    widget.launcherBtn.classList.remove('mri-open');
  }

  /**
   * Handle input field keypress (Enter to send, Shift+Enter for newline)
   */
  function handleInputKeydown(e) {
    if (e.key === 'Enter' && !e.shiftKey) {
      e.preventDefault();
      sendMessage();
    } else if (e.key === 'Escape') {
      closeChat();
    }
  }

  /**
   * Send a message to the API
   */
  async function sendMessage() {
    const text = widget.inputField.value.trim();

    if (!text) return;
    if (widget.isLoading) return;
    if (text.length > CONFIG.maxMessageLength) {
      alert('Message is too long (max ' + CONFIG.maxMessageLength + ' chars)');
      return;
    }

    // History is captured BEFORE adding the new message, so it holds only
    // earlier turns. Sent only when storage consent is off.
    const history = widget.consentToStore ? [] : buildClientHistory();

    // Add user message
    addMessage('user', text);
    widget.inputField.value = '';

    // Show loading indicator
    widget.isLoading = true;
    addTypingIndicator();

    try {
      const payload = { message: text, consent_to_store: widget.consentToStore === true };
      if (!widget.consentToStore) {
        payload.history = history;
      }
      const response = await fetch(CONFIG.apiBase + '/chat.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        credentials: 'same-origin',
        body: JSON.stringify(payload),
      });

      // Read the JSON body even for 4xx/5xx so the server's safe message shows.
      const data = await response.json().catch(() => ({}));

      removeTypingIndicator();

      if (response.ok && data.success && data.reply) {
        addMessage('assistant', data.reply);
      } else {
        addErrorMessage(data.error || 'No response. Please try again.');
      }
    } catch (err) {
      removeTypingIndicator();
      console.error('Chat error:', err);
      addErrorMessage('Service unavailable. Please email hello@mrakibulislam.com');
    } finally {
      widget.isLoading = false;
      widget.inputField.focus();
    }
  }

  /**
   * Add a user or assistant message to the chat
   */
  function addMessage(role, text) {
    const msgDiv = document.createElement('div');
    msgDiv.className = 'mri-message mri-message-' + role;

    const contentDiv = document.createElement('div');
    contentDiv.className = 'mri-message-content';
    contentDiv.textContent = text;

    msgDiv.appendChild(contentDiv);
    widget.messagesDiv.appendChild(msgDiv);

    // Scroll to latest
    setTimeout(() => {
      widget.messagesDiv.scrollTop = widget.messagesDiv.scrollHeight;
    }, 10);

    widget.messages.push({ role, text, timestamp: new Date() });
  }

  /**
   * Add a system message (e.g., welcome, error)
   */
  function addSystemMessage(text) {
    const msgDiv = document.createElement('div');
    msgDiv.className = 'mri-message mri-message-system';

    const contentDiv = document.createElement('div');
    contentDiv.className = 'mri-message-content';
    contentDiv.textContent = text;

    msgDiv.appendChild(contentDiv);
    widget.messagesDiv.appendChild(msgDiv);

    widget.messages.push({ role: 'system', text, timestamp: new Date() });
  }

  /**
   * Add an error message
   */
  function addErrorMessage(text) {
    const msgDiv = document.createElement('div');
    msgDiv.className = 'mri-message mri-message-error';

    const contentDiv = document.createElement('div');
    contentDiv.className = 'mri-message-content';
    contentDiv.textContent = text;

    // Add email contact info safely
    const emailInfo = document.createElement('small');
    emailInfo.style.display = 'block';
    emailInfo.style.marginTop = '8px';
    emailInfo.textContent = 'Or email hello@mrakibulislam.com';
    contentDiv.appendChild(emailInfo);

    msgDiv.appendChild(contentDiv);
    widget.messagesDiv.appendChild(msgDiv);

    widget.messages.push({ role: 'error', text, timestamp: new Date() });
  }

  /**
   * Show typing indicator while waiting for response
   */
  function addTypingIndicator() {
    const msgDiv = document.createElement('div');
    msgDiv.id = 'mri-typing-indicator';
    msgDiv.className = 'mri-message mri-message-assistant mri-typing';

    const contentDiv = document.createElement('div');
    contentDiv.className = 'mri-message-content';
    contentDiv.innerHTML = '<span></span><span></span><span></span>';

    msgDiv.appendChild(contentDiv);
    widget.messagesDiv.appendChild(msgDiv);

    widget.messagesDiv.scrollTop = widget.messagesDiv.scrollHeight;
  }

  /**
   * Remove typing indicator
   */
  function removeTypingIndicator() {
    const indicator = document.getElementById('mri-typing-indicator');
    if (indicator) indicator.remove();
  }

  /**
   * Check if the service is healthy (optional, non-blocking)
   */
  async function checkHealth() {
    try {
      const response = await fetch(CONFIG.apiBase + '/health.php');
      if (!response.ok) {
        console.warn('AI Consultant service check failed');
      }
    } catch (err) {
      console.warn('AI Consultant service unreachable:', err);
    }
  }

  /**
   * Initialize when DOM is ready
   */
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
