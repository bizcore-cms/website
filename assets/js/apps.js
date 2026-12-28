(() => {
    const body = document.body;
    const csrf = body.dataset.csrfToken;
    const toast = (message) => {
        const region = document.querySelector('#toast-region');
        if (!region) return;
        const item = document.createElement('div');
        item.className = 'toast';
        item.textContent = message;
        region.append(item);
        window.setTimeout(() => item.remove(), 3500);
    };
    const request = async (action, values = {}) => {
        const data = new URLSearchParams({ action, csrf_token: csrf });
        Object.entries(values).forEach(([key, value]) => {
            if (value === undefined || value === null) return;
            if (Array.isArray(value)) value.forEach((item) => data.append(`${key}[]`, item));
            else data.set(key, String(value));
        });
        const response = await fetch('api.php', { method: 'POST', body: data });
        const result = await response.json();
        if (!response.ok) throw new Error(result.error || 'The request could not be completed.');
        return result.data;
    };

    document.addEventListener('click', async (event) => {
        const newDocument = event.target.closest('[data-app-document-new]');
        if (newDocument) {
            const type = newDocument.dataset.appDocumentNew === 'spreadsheet'
                ? 'spreadsheet'
                : (newDocument.dataset.appDocumentNew === 'note' ? 'note' : 'document');
            const title = window.prompt(`Name your ${type}:`);
            if (title === null) return;
            try {
                const result = await request('app-document-create', { document_type: type, title });
                window.location.href = `?view=documents&type=${encodeURIComponent(type)}&id=${result.document_id}`;
            } catch (error) {
                toast(error.message);
            }
            return;
        }

        const install = event.target.closest('[data-app-install]');
        if (install) {
            try {
                const result = await request('apps-install', { app_key: install.dataset.appInstall });
                toast(result.status === 'requested' ? 'Your request was sent to the workspace Host.' : 'Application installed.');
                window.location.reload();
            } catch (error) {
                toast(error.message);
            }
            return;
        }

        const requestOpen = event.target.closest('[data-app-request-open]');
        if (requestOpen) {
            const dialog = document.querySelector('#app-request-dialog');
            if (!dialog) return;
            dialog.querySelector('[name="app_key"]').value = requestOpen.dataset.appKey;
            dialog.querySelector('[name="request_message"]').value = requestOpen.dataset.requestMessage || '';
            dialog.querySelector('[data-request-app-name]').textContent = requestOpen.dataset.appName || 'Request an app';
            dialog.querySelector('[data-request-app-description]').textContent = requestOpen.dataset.appDescription || '';
            const icon = dialog.querySelector('[data-request-app-icon]');
            icon.textContent = (requestOpen.dataset.appName || '?').slice(0, 1).toUpperCase();
            icon.className = `app-icon ${requestOpen.dataset.appIcon || ''}`;
            const learnMore = dialog.querySelector('[data-request-learn-more]');
            learnMore.href = `?view=appzone&app=${encodeURIComponent(requestOpen.dataset.appKey || '')}`;
            if (typeof dialog.showModal === 'function') dialog.showModal();
            else dialog.setAttribute('open', '');
            return;
        }

        const checkout = event.target.closest('[data-billing-checkout]');
        if (checkout) {
            checkout.disabled = true;
            try {
                const result = await request('billing-checkout', {
                    purchase_type: checkout.dataset.purchaseType,
                    item_key: checkout.dataset.itemKey,
                    interval: checkout.dataset.interval || 'month',
                    request_id: checkout.dataset.requestId || ''
                });
                if (!result.checkout_url) throw new Error('Stripe did not return a checkout URL.');
                window.location.assign(result.checkout_url);
            } catch (error) {
                toast(error.message);
                checkout.disabled = false;
            }
            return;
        }

        const planChange = event.target.closest('[data-billing-change-plan]');
        if (planChange) {
            const interval = planChange.dataset.interval || 'month';
            const period = interval === 'year' ? 'annual' : 'monthly';
            if (!window.confirm(`Change this workspace to the selected plan with ${period} billing? Stripe will apply prorated charges or credits.`)) return;
            planChange.disabled = true;
            try {
                await request('billing-plan-change', {
                    plan_key: planChange.dataset.itemKey,
                    interval
                });
                toast('Membership plan updated.');
                window.location.reload();
            } catch (error) {
                toast(error.message);
                planChange.disabled = false;
            }
            return;
        }

        const billingPortal = event.target.closest('[data-billing-portal]');
        if (billingPortal) {
            billingPortal.disabled = true;
            try {
                const result = await request('billing-portal');
                if (!result.portal_url) throw new Error('Stripe did not return a billing portal URL.');
                window.location.assign(result.portal_url);
            } catch (error) {
                toast(error.message);
                billingPortal.disabled = false;
            }
            return;
        }

        const cancelSubscription = event.target.closest('[data-billing-cancel]');
        if (cancelSubscription) {
            if (!window.confirm('Cancel renewal for this subscription at the end of the current billing period?')) return;
            try {
                await request('billing-cancel', { subscription_id: cancelSubscription.dataset.billingCancel });
                toast('Cancellation requested. Stripe will confirm the effective date.');
                window.location.reload();
            } catch (error) {
                toast(error.message);
            }
            return;
        }

        const cancelAppSubscription = event.target.closest('[data-billing-app-cancel]');
        if (cancelAppSubscription) {
            if (!window.confirm('Cancel this application subscription at the end of its current billing period?')) return;
            try {
                await request('billing-app-cancel', { subscription_id: cancelAppSubscription.dataset.billingAppCancel });
                toast('Cancellation requested. Stripe will confirm the effective date.');
                window.location.reload();
            } catch (error) {
                toast(error.message);
            }
            return;
        }

        const removeMember = event.target.closest('[data-team-member-remove]');
        if (removeMember) {
            if (!window.confirm('Remove this Team Member from the workspace? Their personal account and files will remain.')) return;
            try {
                await request('team-member-remove', { member_id: removeMember.dataset.teamMemberRemove });
                window.location.reload();
            } catch (error) {
                toast(error.message);
            }
            return;
        }

        const cancelInvitation = event.target.closest('[data-team-invitation-cancel]');
        if (cancelInvitation) {
            try {
                await request('team-invitation-cancel', { invitation_id: cancelInvitation.dataset.teamInvitationCancel });
                window.location.reload();
            } catch (error) {
                toast(error.message);
            }
            return;
        }

        const uninstall = event.target.closest('[data-app-uninstall]');
        if (uninstall) {
            if (!window.confirm('Uninstall this application from the active workspace?')) return;
            try {
                await request('apps-uninstall', { app_key: uninstall.dataset.appUninstall });
                window.location.reload();
            } catch (error) {
                toast(error.message);
            }
            return;
        }

        const review = event.target.closest('[data-app-review]');
        if (review) {
            const decision = review.dataset.decision;
            if (decision === 'approve' && !window.confirm('Install this application for the active workspace?')) return;
            try {
                await request('apps-review-request', { request_id: review.dataset.appReview, decision });
                window.location.reload();
            } catch (error) {
                toast(error.message);
            }
            return;
        }

        const settings = event.target.closest('[data-app-settings]');
        if (settings) {
            const updated = window.prompt('Edit workspace application settings as a JSON object:', settings.dataset.settings || '{}');
            if (updated === null) return;
            try {
                await request('apps-settings', { app_key: settings.dataset.appSettings, settings_json: updated });
                toast('Application settings saved.');
                window.location.reload();
            } catch (error) {
                toast(error.message);
            }
            return;
        }

        const richCommand = event.target.closest('[data-rich-command]');
        if (richCommand) {
            const command = richCommand.dataset.richCommand;
            const value = richCommand.dataset.richValue || null;
            document.execCommand(command, false, value);
            const editor = richCommand.closest('[data-rich-document]')?.querySelector('[data-document-content]');
            editor?.dispatchEvent(new Event('input', { bubbles: true }));
            editor?.focus();
            return;
        }

        const insertTable = event.target.closest('[data-rich-insert="table"]');
        if (insertTable) {
            const editor = insertTable.closest('[data-rich-document]')?.querySelector('[data-document-content]');
            if (!editor) return;
            document.execCommand('insertHTML', false, '<table><tbody><tr><td>Cell</td><td>Cell</td></tr><tr><td>Cell</td><td>Cell</td></tr></tbody></table><p><br></p>');
            editor.dispatchEvent(new Event('input', { bubbles: true }));
            editor.focus();
            return;
        }

        const imageButton = event.target.closest('[data-rich-image]');
        if (imageButton) {
            imageButton.closest('[data-rich-document]')?.querySelector('[data-rich-image-input]')?.click();
            return;
        }

        const print = event.target.closest('[data-export-pdf]');
        if (print) {
            window.print();
            return;
        }

        const saveToStorage = event.target.closest('[data-save-document-storage]');
        if (saveToStorage) {
            saveToStorage.disabled = true;
            try {
                const result = await request('app-document-save-to-storage', { document_id: saveToStorage.dataset.documentId });
                toast('Export saved to your private BIZCORE Storage drive.');
                saveToStorage.dataset.fileId = result.file_id;
            } catch (error) {
                toast(error.message);
            } finally {
                saveToStorage.disabled = false;
            }
            return;
        }

        const deleteDocument = event.target.closest('[data-document-delete]');
        if (deleteDocument) {
            if (!window.confirm('Move this note to Trash?')) return;
            try {
                await request('app-document-delete', { document_id: deleteDocument.dataset.documentDelete });
                window.location.href = '?view=documents&type=note';
            } catch (error) {
                toast(error.message);
            }
            return;
        }

        const newChat = event.target.closest('[data-assistant-new]');
        if (newChat) {
            try {
                const result = await request('assistant-create');
                window.location.href = `?view=assistant&conversation=${result.conversation_id}`;
            } catch (error) {
                toast(error.message);
            }
            return;
        }

        const deleteChat = event.target.closest('[data-assistant-delete]');
        if (deleteChat) {
            if (!window.confirm('Delete this conversation and its private attachments?')) return;
            try {
                await request('assistant-delete', { conversation_id: deleteChat.dataset.assistantDelete });
                window.location.href = '?view=assistant';
            } catch (error) {
                toast(error.message);
            }
            return;
        }

        const feedback = event.target.closest('[data-assistant-feedback]');
        if (feedback) {
            const message = feedback.closest('[data-message-id]');
            try {
                await request('assistant-feedback', {
                    message_id: message.dataset.messageId,
                    feedback: feedback.dataset.assistantFeedback
                });
                message.querySelectorAll('[data-assistant-feedback]').forEach((button) => {
                    button.setAttribute('aria-pressed', String(button === feedback));
                });
            } catch (error) {
                toast(error.message);
            }
            return;
        }

        if (event.target.closest('[data-copy-response]')) {
            const message = event.target.closest('[data-message-id]');
            const text = message?.querySelector('.assistant-message-bubble')?.innerText || '';
            try {
                await navigator.clipboard.writeText(text);
                toast('Response copied.');
            } catch {
                toast('Could not access the clipboard. Select and copy the response instead.');
            }
            return;
        }

        const regenerate = event.target.closest('[data-assistant-regenerate]');
        if (regenerate) {
            const prior = regenerate.closest('[data-message-id]')?.previousElementSibling;
            const message = prior?.querySelector('.assistant-message-bubble')?.innerText || '';
            const composer = document.querySelector('[data-assistant-form] textarea[name="message"]');
            if (composer && message) {
                composer.value = message;
                composer.requestSubmit();
            }
            return;
        }

        const appsOpen = event.target.closest('[data-assistant-apps-open]');
        if (appsOpen) {
            const drawer = document.querySelector('[data-assistant-apps-drawer]');
            drawer.hidden = false;
            appsOpen.setAttribute('aria-expanded', 'true');
            return;
        }
        if (event.target.closest('[data-assistant-apps-close]')) {
            document.querySelector('[data-assistant-apps-drawer]').hidden = true;
            document.querySelector('[data-assistant-apps-open]').setAttribute('aria-expanded', 'false');
            return;
        }
        if (event.target.closest('[data-quick-note]')) {
            if (!window.confirm('Create a new private workspace note?')) return;
            try {
                const result = await request('app-document-create', { document_type: 'note', title: 'Untitled note' });
                window.location.href = `?view=documents&type=note&id=${result.document_id}`;
            } catch (error) {
                toast(error.message);
            }
        }
    });

    document.querySelector('[data-app-request-form]')?.addEventListener('submit', async (event) => {
        event.preventDefault();
        const form = event.currentTarget;
        const submit = form.querySelector('button[type="submit"]');
        submit.disabled = true;
        try {
            await request('apps-request', Object.fromEntries(new FormData(form)));
            document.querySelector('#app-request-dialog')?.close();
            toast('Your Host received the application request.');
        } catch (error) {
            toast(error.message);
        } finally {
            submit.disabled = false;
        }
    });

    document.querySelectorAll('[data-team-permissions-form]').forEach((form) => {
        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            const submit = form.querySelector('button[type="submit"]');
            const payload = new URLSearchParams({
                action: 'team-member-permissions',
                csrf_token: csrf,
                member_id: form.querySelector('[name="member_id"]').value
            });
            form.querySelectorAll('input[type="checkbox"]:checked').forEach((input) => payload.append(input.name, input.value));
            submit.disabled = true;
            try {
                const response = await fetch('api.php', { method: 'POST', body: payload });
                const result = await response.json();
                if (!response.ok) throw new Error(result.error || 'Could not save Team Member permissions.');
                toast('Team Member permissions saved.');
            } catch (error) {
                toast(error.message);
            } finally {
                submit.disabled = false;
            }
        });
    });

    document.querySelectorAll('[data-marketplace-review-form]').forEach((form) => {
        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            const submit = form.querySelector('button[type="submit"]');
            submit.disabled = true;
            try {
                await request('apps-review-save', Object.fromEntries(new FormData(form)));
                toast('Your review was saved.');
                window.location.reload();
            } catch (error) {
                toast(error.message);
            } finally {
                submit.disabled = false;
            }
        });
    });

    const billingInterval = document.querySelector('#billing-interval');
    billingInterval?.addEventListener('change', () => {
        const annual = billingInterval.value === 'year';
        document.querySelectorAll('[data-month-price]').forEach((item) => { item.hidden = annual; });
        document.querySelectorAll('[data-year-price]').forEach((item) => { item.hidden = !annual; });
        document.querySelectorAll('[data-billing-checkout], [data-billing-change-plan]').forEach((button) => {
            if (button.dataset.purchaseType === 'app') return;
            button.dataset.interval = annual ? 'year' : 'month';
            if (button.dataset.isCurrentPlan === 'true') {
                button.disabled = button.dataset.interval === button.dataset.currentInterval;
                button.textContent = button.disabled ? 'Current plan' : 'Change billing';
            } else if (button.dataset.monthLabel) {
                button.textContent = annual ? button.dataset.yearLabel : button.dataset.monthLabel;
            }
        });
    });

    const appCards = [...document.querySelectorAll('[data-app-card]')];
    let activeCategory = 'all';
    const filterApps = () => {
        const query = document.querySelector('[data-app-search]')?.value.trim().toLowerCase() || '';
        let visible = 0;
        appCards.forEach((card) => {
            const matches = card.dataset.appName.includes(query)
                && (activeCategory === 'all' || card.dataset.appCategoryValue === activeCategory);
            card.hidden = !matches;
            if (matches) visible += 1;
        });
        const empty = document.querySelector('.app-catalog-empty');
        if (empty) empty.hidden = visible > 0;
    };
    document.querySelector('[data-app-search]')?.addEventListener('input', filterApps);
    document.querySelectorAll('[data-app-category]').forEach((button) => {
        button.addEventListener('click', () => {
            activeCategory = button.dataset.appCategory;
            document.querySelectorAll('[data-app-category]').forEach((item) => item.classList.toggle('is-selected', item === button));
            filterApps();
        });
    });

    const documentSearch = document.querySelector('#document-search');
    documentSearch?.addEventListener('input', () => {
        const query = documentSearch.value.trim().toLowerCase();
        document.querySelectorAll('.app-document-row').forEach((row) => {
            row.hidden = !row.innerText.toLowerCase().includes(query);
        });
    });

    document.querySelectorAll('[data-rich-image-input]').forEach((input) => {
        input.addEventListener('change', () => {
            const file = input.files?.[0];
            if (!file) return;
            if (file.size > 1024 * 1024 || !/^image\/(?:png|jpeg|gif|webp)$/.test(file.type)) {
                toast('Choose a PNG, JPEG, GIF, or WebP image smaller than 1 MB.');
                input.value = '';
                return;
            }
            const reader = new FileReader();
            reader.addEventListener('load', () => {
                const editor = input.closest('[data-rich-document]')?.querySelector('[data-document-content]');
                if (!editor || typeof reader.result !== 'string') return;
                document.execCommand('insertHTML', false, `<img src="${reader.result}" alt="">`);
                editor.dispatchEvent(new Event('input', { bubbles: true }));
                editor.focus();
            });
            reader.readAsDataURL(file);
        });
    });

    document.querySelectorAll('[data-rich-document]').forEach((editor) => {
        const content = editor.querySelector('[data-document-content]');
        const title = editor.querySelector('[name="title"]');
        const category = editor.querySelector('[name="category"]');
        const favorite = editor.querySelector('[name="favorite"]');
        const status = editor.querySelector('[data-save-status]');
        let saveTimer;
        const save = async () => {
            status.textContent = 'Saving…';
            try {
                await request('app-document-save', {
                    document_id: editor.dataset.documentId,
                    title: title.value,
                    content: content.innerHTML,
                    format: 'html',
                    category: category?.value || '',
                    favorite: favorite ? Number(favorite.checked) : undefined
                });
                status.textContent = 'Saved';
            } catch (error) {
                status.textContent = 'Save failed';
                toast(error.message);
            }
        };
        const scheduleSave = () => {
            status.textContent = 'Unsaved changes';
            window.clearTimeout(saveTimer);
            saveTimer = window.setTimeout(save, 650);
        };
        [content, title, category, favorite].filter(Boolean).forEach((input) => {
            input.addEventListener(input === favorite ? 'change' : 'input', scheduleSave);
        });
    });

    const chat = document.querySelector('[data-assistant-chat]');
    const chatForm = document.querySelector('[data-assistant-form]');
    if (chat && chatForm) {
        const messageList = chat.querySelector('[data-assistant-messages]');
        const errorBox = chatForm.querySelector('[data-assistant-error]');
        const submit = chatForm.querySelector('button[type="submit"]');
        const appendMessage = (role, text = '') => {
            const article = document.createElement('article');
            article.className = `assistant-message ${role === 'user' ? 'is-user' : 'is-assistant'}`;
            const bubble = document.createElement('div');
            bubble.className = 'assistant-message-bubble';
            bubble.textContent = text;
            article.append(bubble);
            messageList.append(article);
            article.scrollIntoView({ block: 'nearest' });
            return { article, bubble };
        };
        chatForm.addEventListener('submit', async (event) => {
            event.preventDefault();
            const messageField = chatForm.elements.message;
            const text = messageField.value.trim();
            if (!text) return;
            errorBox.hidden = true;
            errorBox.textContent = '';
            submit.disabled = true;
            submit.textContent = 'Thinking…';
            const context = [...chatForm.querySelectorAll('[name="context[]"]:checked')].map((item) => item.value);
            if (!chat.dataset.conversationId || chat.dataset.conversationId === '0') {
                try {
                    const created = await request('assistant-create');
                    chat.dataset.conversationId = created.conversation_id;
                    window.history.replaceState({}, '', `?view=assistant&conversation=${created.conversation_id}`);
                    const history = document.querySelector('.assistant-history-list');
                    const link = document.createElement('a');
                    link.href = `?view=assistant&conversation=${created.conversation_id}`;
                    link.className = 'is-selected';
                    const title = document.createElement('strong');
                    title.textContent = text.slice(0, 180);
                    link.append(title);
                    history.prepend(link);
                } catch (error) {
                    errorBox.textContent = error.message;
                    errorBox.hidden = false;
                    submit.disabled = false;
                    submit.textContent = 'Send';
                    return;
                }
            }
            const userMessage = appendMessage('user', text);
            const assistantMessage = appendMessage('assistant');
            const loader = document.createElement('span');
            loader.className = 'assistant-loading';
            loader.textContent = 'BIZCORE Assistant is responding…';
            assistantMessage.article.append(loader);
            const data = new FormData(chatForm);
            data.set('conversation_id', chat.dataset.conversationId);
            data.set('message', text);
            try {
                const response = await fetch('api.php', { method: 'POST', body: data });
                if (!response.ok || !response.body) {
                    const result = await response.json();
                    throw new Error(result.error || 'The Assistant request failed. Please retry.');
                }
                const reader = response.body.getReader();
                const decoder = new TextDecoder();
                let buffer = '';
                let streamError = '';
                let completed = false;
                while (true) {
                    const { value, done } = await reader.read();
                    if (done) break;
                    buffer += decoder.decode(value, { stream: true });
                    let boundary;
                    while ((boundary = buffer.indexOf('\n\n')) !== -1) {
                        const packet = buffer.slice(0, boundary);
                        buffer = buffer.slice(boundary + 2);
                        const eventName = packet.match(/^event:\s*(.+)$/m)?.[1]?.trim();
                        const dataLine = packet.match(/^data:\s*(.+)$/m)?.[1];
                        if (!eventName || !dataLine) continue;
                        const payload = JSON.parse(dataLine);
                        if (eventName === 'delta') assistantMessage.bubble.textContent += payload.text;
                        if (eventName === 'error') streamError = payload.message || 'The provider could not answer. Please retry.';
                        if (eventName === 'done') completed = true;
                    }
                }
                loader.remove();
                if (streamError || !completed) throw new Error(streamError || 'The connection ended before a response completed. Please retry.');
                messageField.value = '';
                chatForm.querySelector('input[type="file"][name="attachments[]"]').value = '';
                window.location.reload();
            } catch (error) {
                loader.remove();
                if (!assistantMessage.bubble.textContent) assistantMessage.article.remove();
                errorBox.textContent = error.message;
                errorBox.hidden = false;
                if (userMessage.article) userMessage.article.dataset.failed = 'true';
            } finally {
                submit.disabled = false;
                submit.textContent = 'Send';
            }
        });
    }

    const appSearch = document.querySelector('[data-assistant-app-search]');
    const appRows = [...document.querySelectorAll('[data-assistant-app-row]')];
    let assistantCategory = 'all';
    const filterAssistantApps = () => {
        const query = appSearch?.value.trim().toLowerCase() || '';
        appRows.forEach((row) => {
            row.hidden = !row.dataset.appSearchValue.includes(query)
                || (assistantCategory !== 'all' && row.dataset.appCategoryValue !== assistantCategory);
        });
    };
    appSearch?.addEventListener('input', filterAssistantApps);
    document.querySelectorAll('[data-assistant-app-category]').forEach((button) => {
        button.addEventListener('click', () => {
            assistantCategory = button.dataset.assistantAppCategory;
            document.querySelectorAll('[data-assistant-app-category]').forEach((item) => item.classList.toggle('is-selected', item === button));
            filterAssistantApps();
        });
    });
})();
