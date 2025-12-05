<?php
/** @var UserSession $userSession */
$page = 'analyze_chat';
include_once __DIR__ . '/../../_header.php';
?>
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>LLM Chat with Transcript</title>
</head>
<body>
    <div class="d-flex justify-content-left flex-wrap flex-md-nowrap align-items-center pb-2 mb-3 border-bottom">
      <button onclick="window.location.href='<?= $rootURL ?>/projects/<?= $projectId ?>/collections/<?= $collectionCode ?>'" class="btn btn-secondary me-2" ><i class="fa-solid fa-arrow-left"></i> Back</button>
    </div>
  <div class="main-flex">
    <div class="transcript-section" style="min-width: 250px; max-width: 320px;">
      <h5>Transcript</h5>
      <div class="transcript-content-scroll" id="transcriptContent">Loading transcript...</div>
      <hr>
      <h6>Conversations</h6>
      <div id="conversationList" style="overflow-y:auto; max-height:200px; margin-bottom:1rem;"></div>
      <button id="refreshConvosBtn" class="btn btn-sm btn-outline-secondary mb-2">Refresh List</button>
    </div>
    <div class="chat-container">
      <div class="chat-header">
        <h4 class="mb-0"><i class="fa-solid fa-comments"></i> Chat with an LLM about this file</h4>
      </div>
      <div class="chat-messages" id="chatMessages"></div>
      <form class="chat-input-area" id="chatForm" autocomplete="off">
        <input type="text" class="chat-input" id="chatInput" placeholder="Type your question about the transcript..." autocomplete="off" required />
        <!-- <input type="text" class="chat-input" id="convoNameInput" placeholder="Conversation name (e.g. 'Initial Review')" style="max-width:200px;" required /> -->
        <button type="submit" class="btn btn-primary chat-send-btn"><i class="fa-solid fa-paper-plane"></i></button>
      </form>
    </div>
  </div>
  <script>
    // --- Transcript loading ---
    var fileId = "<?=$fileId?>";
    var projectId = "<?=$projectId?>";
    var collectionCode = "<?=$collectionCode?>";
    var rootURL = "<?=$rootURL?>";
    let transcriptLoaded = '';
    function loadTranscript() {
      $.ajax({
        url: rootURL + '/files/content?project_id=' + encodeURIComponent(projectId) + '&collection_code=' + encodeURIComponent(collectionCode) + '&file_name=' + encodeURIComponent(fileId + '.transcript'),
        method: 'GET',
        success: function(response) {
          if (response.content) {
            $('#transcriptContent').text(response.content);
            transcriptLoaded = response.content;
          } else if (response.error_message) {
            $('#transcriptContent').text(response.error_message);
            transcriptLoaded = '';
          } else {
            $('#transcriptContent').text('Transcript not found.');
            transcriptLoaded = '';
          }
        },
        error: function() {
          $('#transcriptContent').text('Error loading transcript.');
          transcriptLoaded = '';
        }
      });
    }
    loadTranscript();
    // --- Chat logic ---
    let chatHistory = [];
    let isStreaming = false;
    let transcriptSent = false;
    let convoId = null; // Will be set when loading a conversation
    function appendMessage(role, content, isMarkdown = false, isStreaming = false) {
      const chatMessages = document.getElementById('chatMessages');
      const msgDiv = document.createElement('div');
      msgDiv.className = 'chat-message ' + (role === 'user' ? 'user' : 'llm');
      const bubble = document.createElement('div');
      bubble.className = 'chat-bubble';
      if (isStreaming) {
        bubble.innerHTML = '<span class="chat-spinner"></span> <span style="color:#888;">LLM is thinking...</span>';
      } else if (isMarkdown && window.marked) {
        bubble.innerHTML = window.marked.parse(content);
      } else {
        bubble.textContent = content;
      }
      msgDiv.appendChild(bubble);
      chatMessages.appendChild(msgDiv);
      chatMessages.scrollTop = chatMessages.scrollHeight;
      return bubble;
    }
    // --- Streaming LLM chat, refactored to match original analyze.php logic ---
    async function streamLLMChat(prompt, updateBubble, model='DeepSeek-R1', fileId, convoName, transcript, convoHistory, convoId = null) {
      let systemPrompt = "You are a helpful assistant. Answer questions about the transcript and provide helpful, concise, and accurate responses.";
      try {
        const response = await fetch(rootURL + '/llm/stream', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ prompt: prompt, system_prompt: systemPrompt, model: model, file_id: fileId, convo_name: convoName, transcript: transcript, convo_history: convoHistory, convo_id: convoId })
        });
        if (!response.ok) {
          updateBubble.textContent = 'Error: ' + response.status;
          return;
        }
        const reader = response.body.getReader();
        const decoder = new TextDecoder();
        let completeResponse = '';
        let responseStarted = false;
        let convoIdSet = false;
        while (true) {
          const { done, value } = await reader.read();
          if (done) break;
          const chunk = decoder.decode(value, { stream: true });
          // Parse SSE lines
          const lines = chunk.split('\n');
          let foundDataLine = false;
          for (let i = 0; i < lines.length; i++) {
            const line = lines[i];
            if (line.startsWith('event: convo_id')) {
              // The next line should be data: <id>
              const dataLine = lines[i + 1];
              if (dataLine && dataLine.startsWith('data: ')) {
                const newConvoId = dataLine.substring(6).trim();
                if (newConvoId && !convoIdSet) {
                  convoId = newConvoId;
                  window.convoId = convoId;
                  convoIdSet = true;
                }
                i++; // Skip the data line
              }
              continue;
            }
            if (line.startsWith('data: ')) {
              foundDataLine = true;
              const data = line.substring(6);
              if (data === '[DONE]') continue;
              // Only try to parse as JSON if it looks like JSON
              if (data.trim().startsWith('{') || data.trim().startsWith('[')) {
                try {
                  const jsonData = JSON.parse(data);
                  const content = jsonData.choices?.[0]?.delta?.content || '';
                  if (content) {
                    completeResponse += content;
                    responseStarted = true;
                    if (window.marked) {
                      updateBubble.innerHTML = window.marked.parse(completeResponse);
                    } else {
                      updateBubble.textContent = completeResponse;
                    }
                  }
                } catch (e) {
                  completeResponse += data;
                  responseStarted = true;
                  if (window.marked) {
                    updateBubble.innerHTML = window.marked.parse(completeResponse);
                  } else {
                    updateBubble.textContent = completeResponse;
                  }
                }
              } else {
                completeResponse += data;
                responseStarted = true;
                if (window.marked) {
                  updateBubble.innerHTML = window.marked.parse(completeResponse);
                } else {
                  updateBubble.textContent = completeResponse;
                }
              }
            }
          }
          // If no data: line found, just append the chunk as plain text
          if (!foundDataLine) {
            // Only display content after </think>
            let displayChunk = chunk;
            const thinkTag = '</think>';
            const thinkIdx = chunk.indexOf(thinkTag);
            if (thinkIdx !== -1) {
              displayChunk = chunk.substring(thinkIdx + thinkTag.length);
            } else {
              // If </think> not found and nothing has been displayed yet, don't show anything
              if (!completeResponse) displayChunk = '';
            }
            if (displayChunk && displayChunk.length > 0) responseStarted = true;
            completeResponse += displayChunk;
            if (window.marked) {
              updateBubble.innerHTML = window.marked.parse(completeResponse);
            } else {
              updateBubble.textContent = completeResponse;
            }
          }
          // Remove spinner as soon as response starts
          if (responseStarted && updateBubble.classList && typeof updateBubble.classList.remove === 'function') {
            updateBubble.classList.remove('llm-loading');
          }
        }
      } catch (err) {
        updateBubble.textContent = 'Error: ' + err;
      }
    }
    $('#chatForm').on('submit', async function(e) {
      e.preventDefault();
      if (isStreaming) return;
      const input = document.getElementById('chatInput');
      // const convoNameInput = document.getElementById('convoNameInput');
      const userMsg = input.value.trim();
      convoName = userMsg.split(' ', 2).join(' ').trim(); // Extract convo name from user message
      convoName = convoName.substring(0, 20) + '...';
      if (!userMsg || !convoName) return;
      // Add user message to chat
      let transcript = '';
      if (!transcriptSent) {
        transcript = transcriptLoaded;
        transcriptSent = true; // Mark transcript as sent
      }
      appendMessage('user', userMsg);
      input.value = '';
      // Add LLM streaming placeholder
      isStreaming = true;
      const llmBubble = appendMessage('llm', '', true, true);
      // Only include transcript for the first user message
      let prompt = '';
      // Only add the current user message to the prompt
      prompt = userMsg;
      // Capture the LLM response
      let llmResponse = '';
      // Send file_id and convo_name in POST
      // Always use the latest global convoId for follow-up messages
      await streamLLMChat(prompt, {
        set innerHTML(val) { llmBubble.innerHTML = val; llmResponse = llmBubble.textContent; },
        set textContent(val) { llmBubble.textContent = val; llmResponse = val; },
        get innerHTML() { return llmBubble.innerHTML; },
        get textContent() { return llmBubble.textContent; },
        get classList() { return llmBubble.classList; }
      }, 'DeepSeek-R1', fileId, convoName, transcript, chatHistory, window.convoId || convoId);
      // After streaming, add LLM response to chat history
      chatHistory.push({ role: 'user', content: userMsg });
      if (llmResponse && llmResponse.trim()) {
        chatHistory.push({ role: 'assistant', content: llmResponse.trim() });
      }
      isStreaming = false;
    });
    // --- Conversation List Sidebar ---
    function loadConversationList() {
      $.get(rootURL + '/llm/list-conversations', { file_id: fileId }, function(data) {
        const listDiv = document.getElementById('conversationList');
        listDiv.innerHTML = '';
        if (Array.isArray(data) && data.length > 0) {
          data.forEach(function(convo) {
            const btn = document.createElement('button');
            btn.className = 'btn btn-sm btn-outline-primary w-100 mb-1';
            btn.textContent = convo.convo_name;
            btn.onclick = function() { loadConversationById(convo.id); };
            listDiv.appendChild(btn);
          });
        } else {
          listDiv.innerHTML = '<div class="text-muted">No conversations found.</div>';
        }
      });
    }
    function loadConversationById(newConvoId) {
      convoId = newConvoId; // Set global convoId
      $.get(rootURL + '/llm/get-convo', { file_id: fileId, convo_id: convoId }, function(messages) {
        chatHistory = Array.isArray(messages) ? messages : [];
        const chatMessages = document.getElementById('chatMessages');
        chatMessages.innerHTML = '';
        chatHistory.forEach(function(m) {
          // Only display content after </think> tag
          let content = m.content;
          const thinkTag = '</think>';
          const idx = content.indexOf(thinkTag);
          if (idx !== -1) {
            content = content.substring(idx + thinkTag.length);
          }
          // Render all loaded messages as markdown if window.marked is available
          appendMessage(m.role, content, true);
        });
        // document.getElementById('convoNameInput').value = convoName;
      });
    }
    $('#refreshConvosBtn').on('click', loadConversationList);
    // Initial load
    loadConversationList();
  </script>
</body>
<?php
  include_once __DIR__ . '/../../_footer.php';
?>
