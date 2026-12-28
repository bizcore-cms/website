(() => {
    const body = document.body;
    const appearance = document.querySelector('#appearance');
    const search = document.querySelector('#file-search');
    const fileRows = [...document.querySelectorAll('#file-list tr[data-searchable]')];
    const emptySearch = document.querySelector('#empty-search');
    const popover = document.querySelector('#notification-popover');
    const notificationButton = document.querySelector('[data-notifications]');
    const menuButton = document.querySelector('[data-open-menu]');
    const toastRegion = document.querySelector('#toast-region');
    const assistantDrawer = document.querySelector('#assistant-drawer');
    const newMenu = document.querySelector('#new-menu');
    const resourceDialog = document.querySelector('#resource-dialog');
    const eventDialog = document.querySelector('#event-dialog');
    const resourceForm = document.querySelector('#resource-dialog-form');
    const fileInput = document.querySelector('#resource-file');
    const folderDialog = document.querySelector('#storage-folder-dialog');
    const folderForm = document.querySelector('#storage-folder-form');

    const setTheme = (value) => {
        const prefersDark = window.matchMedia('(prefers-color-scheme: dark)').matches;
        const isDark = value === 'dark' || (value === 'system' && prefersDark);
        body.dataset.theme = isDark ? 'dark' : 'light';
    };

    const savedAppearance = body.dataset.userAppearance
        || localStorage.getItem('bizcore-appearance')
        || 'system';
    appearance.value = ['light', 'dark', 'system'].includes(savedAppearance) ? savedAppearance : 'light';
    setTheme(appearance.value);

    appearance.addEventListener('change', async () => {
        localStorage.setItem('bizcore-appearance', appearance.value);
        setTheme(appearance.value);
        if (body.dataset.saveAppearance !== 'true') return;

        try {
            const response = await fetch('account.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' },
                body: new URLSearchParams({
                    action: 'appearance',
                    appearance: appearance.value,
                    csrf_token: body.dataset.csrfToken
                })
            });
            if (!response.ok) throw new Error('Appearance preference save failed.');
        } catch {
            showToast('Could not save your appearance preference to your account. It remains saved on this browser.');
        }
    });

    window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', () => {
        if (appearance.value === 'system') setTheme('system');
    });

    search.addEventListener('input', () => {
        const query = search.value.trim().toLowerCase();
        let visibleCount = 0;
        fileRows.forEach((row) => {
            const matches = row.dataset.searchable.includes(query);
            row.hidden = !matches;
            if (matches) visibleCount += 1;
        });
        emptySearch.hidden = visibleCount > 0;
    });

    document.addEventListener('keydown', (event) => {
        if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 'k') {
            event.preventDefault();
            search.focus();
        }
        if (event.key === 'Escape') {
            popover.hidden = true;
            notificationButton.setAttribute('aria-expanded', 'false');
            closeMenu();
            closeAssistant();
        }
        if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 'n' && body.classList.contains('assistant-open')) {
            event.preventDefault();
            openResourceDialog('project');
        }
    });

    const closeMenu = () => {
        body.classList.remove('menu-open');
        menuButton.setAttribute('aria-expanded', 'false');
    };

    const closeAssistant = () => {
        body.classList.remove('assistant-open');
        assistantDrawer.hidden = true;
        document.querySelectorAll('.nav-item[data-section="Assistant"]').forEach((item) => {
            item.classList.remove('is-active');
            item.removeAttribute('aria-current');
            item.setAttribute('aria-expanded', 'false');
        });
    };

    menuButton.addEventListener('click', () => {
        const isOpen = body.classList.toggle('menu-open');
        menuButton.setAttribute('aria-expanded', String(isOpen));
    });

    document.querySelectorAll('[data-close-menu]').forEach((element) => {
        element.addEventListener('click', closeMenu);
    });
    document.querySelector('[data-close-assistant]').addEventListener('click', closeAssistant);

    notificationButton.addEventListener('click', () => {
        const isOpen = popover.hidden;
        popover.hidden = !isOpen;
        notificationButton.setAttribute('aria-expanded', String(isOpen));
    });

    const openResourceDialog = (type) => {
        if (!resourceDialog) return;
        const titles = {
            project: 'New project',
            file: 'New file',
            folder: 'New folder',
            message: 'New workspace message',
            note: 'New note',
            spreadsheet: 'New spreadsheet',
            document: 'New document'
        };
        const typeField = resourceDialog.querySelector('#resource-type');
        const title = resourceDialog.querySelector('#resource-dialog-title');
        const name = resourceDialog.querySelector('#resource-name');
        const nameLabel = resourceDialog.querySelector('#resource-name-label');
        const bodyLabel = resourceDialog.querySelector('#resource-body-label');
        const fileLabel = resourceDialog.querySelector('#resource-file-label');
        const fileInput = resourceDialog.querySelector('#resource-file');
        const replaceFileField = resourceDialog.querySelector('#storage-upload-replace-file');
        const submitButton = resourceDialog.querySelector('button[type="submit"]');
        const isFile = type === 'file';
        typeField.value = type;
        title.textContent = titles[type] || 'Create item';
        name.value = '';
        name.placeholder = type === 'message' ? 'Subject' : 'Give this item a name';
        nameLabel.hidden = isFile;
        name.required = !isFile;
        bodyLabel.hidden = type !== 'message';
        bodyLabel.querySelector('textarea').required = type === 'message';
        fileLabel.hidden = !isFile;
        fileInput.required = isFile;
        fileInput.value = '';
        replaceFileField.value = '';
        submitButton.textContent = isFile ? 'Upload' : 'Create';
        submitButton.disabled = false;
        const uploadStatus = resourceDialog.querySelector('#storage-upload-status');
        uploadStatus.hidden = true;
        uploadStatus.querySelector('progress').value = 0;
        uploadStatus.querySelector('span').textContent = '';
        if (typeof resourceDialog.showModal === 'function') resourceDialog.showModal();
        else resourceDialog.setAttribute('open', '');
        (isFile ? fileInput : name).focus();
    };

    const openEventDialog = () => {
        if (!eventDialog) {
            window.location.href = '?view=calendar&new_event=1';
            return;
        }
        if (typeof eventDialog.showModal === 'function') eventDialog.showModal();
        else eventDialog.setAttribute('open', '');
        eventDialog.querySelector('input[name="title"]')?.focus();
    };

    let toastTimer;
    const showToast = (message) => {
        const toast = document.createElement('div');
        toast.className = 'toast';
        toast.textContent = message;
        toastRegion.replaceChildren(toast);
        window.clearTimeout(toastTimer);
        toastTimer = window.setTimeout(() => toast.remove(), 3600);
    };

    const storageRequest = async (action, values = {}) => {
        const response = await fetch('api.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' },
            body: new URLSearchParams({
                action,
                csrf_token: body.dataset.csrfToken,
                ...values
            })
        });
        const result = await response.json();
        if (!response.ok) throw new Error(result.error || 'The storage action failed.');
        return result.data || {};
    };

    const uploadToCloudStorage = async () => {
        const status = document.querySelector('#storage-upload-status');
        const progress = document.querySelector('#storage-upload-progress');
        const message = document.querySelector('#storage-upload-message');
        const submitButton = resourceForm.querySelector('button[type="submit"]');
        status.hidden = false;
        progress.value = 0;
        message.textContent = 'Reserving storage…';
        submitButton.disabled = true;
        let reservationId = '';
        try {
            const file = fileInput.files[0];
            if (!file) throw new Error('Choose a file to upload.');
            if (resourceForm.dataset.cloudUpload !== 'true') {
                throw new Error('No storage drive is provisioned for this account.');
            }
            const upload = await storageRequest('storage-upload-init', {
                drive_id: document.querySelector('#storage-upload-drive').value,
                folder_id: document.querySelector('#storage-upload-folder').value,
                replace_file_id: document.querySelector('#storage-upload-replace-file').value,
                file_name: file.name,
                size_bytes: String(file.size)
            });
            reservationId = upload.reservation_id;
            message.textContent = 'Uploading to Cloudflare R2…';
            await new Promise((resolve, reject) => {
                const request = new XMLHttpRequest();
                request.open('PUT', upload.url);
                Object.entries(upload.headers || {}).forEach(([name, value]) => request.setRequestHeader(name, value));
                request.upload.addEventListener('progress', (event) => {
                    if (!event.lengthComputable) return;
                    progress.value = Math.floor((event.loaded / event.total) * 100);
                    message.textContent = `Uploading… ${progress.value}%`;
                });
                request.addEventListener('load', () => {
                    if (request.status >= 200 && request.status < 300) resolve();
                    else reject(new Error('Cloudflare R2 rejected the upload. Check the bucket CORS policy and try again.'));
                });
                request.addEventListener('error', () => reject(new Error('The upload connection failed. Check your internet connection and R2 bucket CORS settings.')));
                request.addEventListener('abort', () => reject(new Error('The upload was cancelled.')));
                request.send(file);
            });
            message.textContent = 'Verifying the uploaded file…';
            await storageRequest('storage-upload-complete', { reservation_id: reservationId });
            progress.value = 100;
            message.textContent = 'Upload complete.';
            resourceDialog.close();
            window.location.reload();
        } catch (error) {
            if (reservationId) {
                try {
                    await storageRequest('storage-upload-cancel', { reservation_id: reservationId });
                } catch {
                    // The reservation cleanup job expires and removes abandoned objects.
                }
            }
            message.textContent = error.message;
            showToast(error.message);
            submitButton.disabled = false;
        }
    };

    if (resourceForm && fileInput) {
        resourceForm.addEventListener('submit', (event) => {
            if (resourceForm.querySelector('#resource-type').value !== 'file') return;
            event.preventDefault();
            void uploadToCloudStorage();
        });
        const dropTarget = resourceForm.querySelector('#resource-file-label');
        dropTarget.addEventListener('dragover', (event) => {
            event.preventDefault();
            dropTarget.classList.add('is-dragging');
        });
        dropTarget.addEventListener('dragleave', () => dropTarget.classList.remove('is-dragging'));
        dropTarget.addEventListener('drop', (event) => {
            event.preventDefault();
            dropTarget.classList.remove('is-dragging');
            if (event.dataTransfer?.files.length) {
                fileInput.files = event.dataTransfer.files;
                document.querySelector('#storage-upload-message').textContent = event.dataTransfer.files[0].name;
            }
        });
    }

    document.querySelectorAll('[data-storage-folder-new]').forEach((button) => {
        button.addEventListener('click', () => {
            folderForm.elements.drive_id.value = button.dataset.driveId;
            folderForm.elements.folder_id.value = button.dataset.folderId || '';
            folderForm.elements.name.value = '';
            if (typeof folderDialog.showModal === 'function') folderDialog.showModal();
            else folderDialog.setAttribute('open', '');
            folderForm.elements.name.focus();
        });
    });

    if (folderForm) {
        folderForm.addEventListener('submit', async (event) => {
            event.preventDefault();
            try {
                await storageRequest('storage-folder-create', Object.fromEntries(new FormData(folderForm)));
                window.location.reload();
            } catch (error) {
                showToast(error.message);
            }
        });
    }

    const storageBrowser = document.querySelector('#storage-browser');
    const storageLayoutButtons = [...document.querySelectorAll('[data-storage-layout]')];
    if (storageBrowser && storageLayoutButtons.length) {
        const savedLayout = localStorage.getItem('bizcore-storage-layout') === 'grid' ? 'grid' : 'list';
        storageBrowser.classList.toggle('is-grid', savedLayout === 'grid');
        storageLayoutButtons.forEach((button) => {
            button.setAttribute('aria-pressed', String(button.dataset.storageLayout === savedLayout));
            button.addEventListener('click', () => {
                const layout = button.dataset.storageLayout;
                storageBrowser.classList.toggle('is-grid', layout === 'grid');
                localStorage.setItem('bizcore-storage-layout', layout);
                storageLayoutButtons.forEach((candidate) => {
                    candidate.setAttribute('aria-pressed', String(candidate === button));
                });
            });
        });
    }

    const storageSearch = document.querySelector('#storage-search');
    storageSearch?.addEventListener('input', () => {
        const query = storageSearch.value.trim().toLowerCase();
        document.querySelectorAll('[data-storage-search-row]').forEach((row) => {
            row.hidden = !row.dataset.searchName.includes(query);
        });
    });

    document.addEventListener('click', async (event) => {
        const driveButton = event.target.closest('[data-storage-create-drive]');
        if (driveButton) {
            try {
                await storageRequest('storage-drive-create');
                window.location.reload();
            } catch (error) {
                showToast(error.message);
            }
            return;
        }

        const fileButton = event.target.closest('[data-storage-file-action]');
        if (fileButton) {
            const fileId = fileButton.dataset.fileId;
            const action = fileButton.dataset.storageFileAction;
            try {
                if (action === 'rename') {
                    const name = window.prompt('New file name:', fileButton.dataset.fileName || '');
                    if (name === null) return;
                    await storageRequest('storage-file-rename', { file_id: fileId, name });
                } else if (action === 'move') {
                    const folder = window.prompt('Destination folder ID (leave blank for the drive root):', '');
                    if (folder === null) return;
                    await storageRequest('storage-file-move', { file_id: fileId, folder_id: folder });
                } else if (action === 'copy') {
                    if (!window.confirm('Create a separate copy of this file?')) return;
                    await storageRequest('storage-file-copy', { file_id: fileId });
                } else if (action === 'trash') {
                    if (!window.confirm('Move this file to Trash?')) return;
                    await storageRequest('storage-file-trash', { file_id: fileId });
                } else if (action === 'restore') {
                    await storageRequest('storage-file-restore', { file_id: fileId });
                } else if (action === 'purge') {
                    if (!window.confirm('Permanently delete this file? This cannot be undone.')) return;
                    await storageRequest('storage-file-purge', { file_id: fileId });
                } else if (action === 'favorite') {
                    await storageRequest('storage-favorite', {
                        file_id: fileId,
                        favorite: fileButton.dataset.favorite === '1' ? '0' : '1'
                    });
                } else if (action === 'share') {
                    const email = window.prompt('Team Member email:');
                    if (!email) return;
                    const permission = window.prompt('Permission: view, edit, or download', 'view');
                    if (!permission) return;
                    const expiresAt = window.prompt('Optional expiration date (YYYY-MM-DD), or leave blank:', '');
                    if (expiresAt === null) return;
                    await storageRequest('storage-share', { file_id: fileId, email, permission, expires_at: expiresAt });
                } else if (action === 'history') {
                    const response = await fetch(`api.php?action=storage-file-versions&id=${encodeURIComponent(fileId)}`);
                    const result = await response.json();
                    if (!response.ok) throw new Error(result.error || 'Could not load versions.');
                    const versions = result.versions.map((version) => `v${version.version_number} · ${version.size_bytes} bytes · ${version.created_at}`).join('\n');
                    window.alert(versions || 'No previous versions.');
                    return;
                } else if (action === 'share-history') {
                    const response = await fetch(`api.php?action=storage-file-shares&id=${encodeURIComponent(fileId)}`);
                    const result = await response.json();
                    if (!response.ok) throw new Error(result.error || 'Could not load share history.');
                    const shares = result.shares.map((share) => {
                        const recipient = `${share.first_name} ${share.last_name} (${share.email})`;
                        return `#${share.id} ${recipient} · ${share.permission} · ${share.revoked_at ? 'revoked ' + share.revoked_at : share.expires_at ? 'expires ' + share.expires_at : 'active'}`;
                    }).join('\n');
                    const events = result.history.map((item) => `${item.action} by ${item.first_name} ${item.last_name} · ${item.created_at}`).join('\n');
                    window.alert(`${shares || 'This file has not been shared.'}${events ? `\n\nHistory:\n${events}` : ''}`);
                    const activeShareIds = result.shares.filter((share) => !share.revoked_at).map((share) => String(share.id));
                    if (activeShareIds.length) {
                        const revokeId = window.prompt(`Enter a share ID to revoke (${activeShareIds.join(', ')}), or leave blank:`, '');
                        if (revokeId && activeShareIds.includes(revokeId)) {
                            await storageRequest('storage-share-revoke', { share_id: revokeId });
                            window.location.reload();
                        }
                    }
                    return;
                } else if (action === 'replace') {
                    openResourceDialog('file');
                    document.querySelector('#storage-upload-replace-file').value = fileId;
                    return;
                }
                window.location.reload();
            } catch (error) {
                showToast(error.message);
            }
            return;
        }

        const folderButton = event.target.closest('[data-storage-folder-action]');
        if (folderButton) {
            const folderId = folderButton.dataset.folderId;
            const action = folderButton.dataset.storageFolderAction;
            const base = { storage_folder_id: folderId };
            try {
                if (action === 'rename') {
                    const name = window.prompt('New folder name:', folderButton.dataset.folderName || '');
                    if (name === null) return;
                    await storageRequest('storage-folder-rename', { ...base, name });
                } else if (action === 'move') {
                    const folder = window.prompt('Destination folder ID (leave blank for the drive root):', '');
                    if (folder === null) return;
                    await storageRequest('storage-folder-move', { ...base, folder_id: folder });
                } else if (action === 'share') {
                    const email = window.prompt('Team Member email:');
                    if (!email) return;
                    const permission = window.prompt('Permission: view, edit, or download', 'view');
                    if (!permission) return;
                    const expiresAt = window.prompt('Optional expiration date (YYYY-MM-DD), or leave blank:', '');
                    if (expiresAt === null) return;
                    await storageRequest('storage-share', { ...base, resource_type: 'folder', email, permission, expires_at: expiresAt });
                } else if (action === 'trash') {
                    if (!window.confirm('Move this folder and its contents to Trash?')) return;
                    await storageRequest('storage-folder-trash', base);
                } else if (action === 'restore') {
                    await storageRequest('storage-folder-restore', base);
                } else if (action === 'purge') {
                    if (!window.confirm('Permanently delete this folder and its trashed contents?')) return;
                    await storageRequest('storage-folder-purge', base);
                }
                window.location.reload();
            } catch (error) {
                showToast(error.message);
            }
        }
    });

    document.addEventListener('click', (event) => {
        const target = event.target.closest('[data-section], [data-action], [data-app], [data-project], [data-new-type], [data-open-event], [data-close-dialog]');
        if (!target) return;

        if (target.hasAttribute('data-close-dialog')) {
            target.closest('dialog')?.close();
            return;
        }
        if (target.hasAttribute('data-open-event')) {
            openEventDialog();
            return;
        }
        if (target.dataset.newType) {
            if (target.dataset.newType === 'event') {
                window.location.href = '?view=calendar&new_event=1';
                return;
            }
            if (newMenu) newMenu.hidden = true;
            openResourceDialog(target.dataset.newType);
            return;
        }

        if (target.dataset.section === 'Assistant') {
            body.classList.add('assistant-open');
            assistantDrawer.hidden = false;
            document.querySelectorAll('.nav-item[data-section]').forEach((item) => {
                const isAssistant = item === target;
                item.classList.toggle('is-active', isAssistant);
                if (isAssistant) item.setAttribute('aria-current', 'page');
                else item.removeAttribute('aria-current');
                if (isAssistant) item.setAttribute('aria-expanded', 'true');
            });
            closeMenu();
            return;
        }

        if (target.dataset.section === 'Dashboard') {
            closeAssistant();
            document.querySelectorAll('.nav-item[data-section]').forEach((item) => {
                item.classList.toggle('is-active', item === target);
                if (item === target) item.setAttribute('aria-current', 'page');
                else item.removeAttribute('aria-current');
            });
            closeMenu();
            return;
        }

        const section = target.dataset.section;
        if (section) {
            closeAssistant();
            showToast(`${section} isn’t part of this dashboard preview yet.`);
            closeMenu();
            return;
        }

        if (target.dataset.project) {
            document.querySelectorAll('[data-project]').forEach((project) => {
                const isSelected = project === target;
                project.classList.toggle('is-selected', isSelected);
                if (isSelected) project.setAttribute('aria-current', 'page');
                else project.removeAttribute('aria-current');
            });
            showToast(`${target.dataset.project} is sample project data and can’t be opened yet.`);
            return;
        }

        const app = target.dataset.app;
        if (app) {
            showToast(`${app} is shown as a preview shortcut; the app isn’t connected yet.`);
            return;
        }

        const messages = {
            create: 'File creation and uploads need the BIZCORE backend, which isn’t connected in this preview.',
            'new-project': 'Project creation needs the BIZCORE backend, which isn’t connected in this preview.',
            upgrade: 'Membership plans and checkout will be available when billing is configured.',
            help: 'The help center will be available in a later preview.',
            support: 'Support messaging isn’t connected in this preview.',
            profile: 'Account settings aren’t connected in this preview.',
            'file-options': 'File actions need connected storage and aren’t available in this preview.',
            calendar: 'Calendar events are sample data; calendar actions aren’t connected yet.',
        };
        if (target.dataset.action === 'create') {
            if (newMenu) {
                newMenu.hidden = !newMenu.hidden;
                target.setAttribute('aria-expanded', String(!newMenu.hidden));
            }
            return;
        }
        if (target.dataset.action === 'new-project') {
            openResourceDialog('project');
            return;
        }
        if (target.dataset.action === 'calendar') {
            window.location.href = '?view=calendar';
            return;
        }
        if (target.dataset.action in messages) showToast(messages[target.dataset.action]);
    });

    document.addEventListener('click', (event) => {
        if (newMenu && !event.target.closest('.new-menu-wrap')) {
            newMenu.hidden = true;
            document.querySelector('[data-action="create"]')?.setAttribute('aria-expanded', 'false');
        }
    });

    if (new URLSearchParams(window.location.search).has('new_event')) openEventDialog();
    if (new URLSearchParams(window.location.search).has('event') && eventDialog && eventDialog.dataset.editEvent) openEventDialog();
})();
