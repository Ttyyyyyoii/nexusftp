import { defineStore } from 'pinia'
import { useConnectionStore } from './connection'

export const useUploadQueueStore = defineStore('uploadQueue', {
  state: () => ({
    batches: [],
    isProcessing: false,
    onAllDoneCallback: null,
  }),

  getters: {
    activeBatch: (state) => state.batches.find(b => b.status === 'processing'),
    pendingBatches: (state) => state.batches.filter(b => b.status === 'pending'),
    doneBatches: (state) => state.batches.filter(b => b.status === 'done' || b.status === 'done_with_errors'),
    totalActiveFiles: (state) => {
      const active = state.batches.find(b => b.status === 'processing')
      if (!active) return 0
      return active.files.filter(f => f.status === 'uploading').length
    },
    hasPendingWork: (state) => state.batches.some(b => b.status === 'pending' || b.status === 'processing'),
  },

  actions: {
    /**
     * Enregistre un écouteur déclenché à la fin du traitement de tous les lots
     * @param {Function} cb 
     */
    onAllDone(cb) {
      this.onAllDoneCallback = cb
    },

    /**
     * Ajoute un nouveau lot de fichiers dans la file d'attente
     * @param {File[]} files 
     * @param {string} remotePath 
     * @returns {string} ID du lot
     */
    addBatch(files, remotePath) {
      const batchId = `batch_${Date.now()}_${Math.random().toString(36).slice(2, 7)}`
      const batch = {
        id: batchId,
        remotePath,
        status: 'pending',
        createdAt: Date.now(),
        files: files.map((file, index) => ({
          id: `${batchId}_f${index}`,
          file,
          name: file.name,
          size: file.size,
          relativePath: file.webkitRelativePath || file.customPath || '',
          status: 'pending',
          progress: 0,
          error: null,
        }))
      }
      this.batches.push(batch)

      if (!this.isProcessing) {
        this._processNext()
      }

      return batchId
    },

    /**
     * Traite le lot suivant avec contrle du taux de concurrenc
     */
    async _processNext() {
      const nextBatch = this.batches.find(b => b.status === 'pending')
      if (!nextBatch) {
        this.isProcessing = false
        if (this.onAllDoneCallback) {
          this.onAllDoneCallback()
        }
        return
      }

      this.isProcessing = true
      nextBatch.status = 'processing'

      const connectionStore = useConnectionStore()
      let maxSimultaneous = 3

      try {
        const { useSettingsStore } = await import('./settings')
        const planLimit = useSettingsStore().planLimits?.maxSimultaneous
        if (planLimit && planLimit < 3) maxSimultaneous = 3
      } catch (e) { }

      let sessionExpired = false
      const total = nextBatch.files.length
      let batchFinished = false

      while (!batchFinished && !sessionExpired) {
        let activeUploads = 0
        let currentIndex = 0
        let hasErrorsInPass = false

        await new Promise((resolve) => {
          const launchNext = () => {
            let nextPendingIdx = -1
            for (let i = currentIndex; i < total; i++) {
              if (nextBatch.files[i].status === 'pending') {
                nextPendingIdx = i
                break
              }
            }

            if (nextPendingIdx === -1) {
              if (activeUploads === 0) resolve()
              return
            }

            while (activeUploads < maxSimultaneous && nextPendingIdx !== -1 && !sessionExpired) {
              currentIndex = nextPendingIdx + 1
              const fileEntry = nextBatch.files[nextPendingIdx]

              activeUploads++
              fileEntry.status = 'uploading'

              let targetPath = nextBatch.remotePath
              if (fileEntry.relativePath && fileEntry.relativePath.includes('/')) {
                const parts = fileEntry.relativePath.split('/')
                parts.pop()
                const relDir = parts.join('/')
                const base = targetPath === '/' ? '' : targetPath.replace(/\/$/, '')
                targetPath = base + '/' + relDir
              }

              connectionStore.uploadFile(fileEntry.file, targetPath)
                .then(() => {
                  fileEntry.status = 'done'
                  fileEntry.progress = 100
                })
                .catch((err) => {
                  const isSessionError = err.message?.toLowerCase?.().match(/(session|connect|login|authentification|401|unauthorized)/)
                  if (isSessionError && !sessionExpired) {
                    sessionExpired = true
                    for (let i = 0; i < total; i++) {
                      if (nextBatch.files[i].status === 'pending' || nextBatch.files[i].status === 'uploading') {
                        nextBatch.files[i].status = 'error'
                        nextBatch.files[i].error = 'Session expirée'
                      }
                    }
                    this.batches.forEach(b => {
                      if (b.status === 'pending') {
                        b.status = 'done_with_errors'
                        b.files.forEach(f => { f.status = 'error'; f.error = 'Session expirée' })
                      }
                    })
                    window.dispatchEvent(new CustomEvent('upload-session-expired'))
                  } else if (!sessionExpired) {
                    fileEntry.status = 'error'
                    fileEntry.error = err.message
                    hasErrorsInPass = true
                  }
                })
                .finally(() => {
                  activeUploads--
                  launchNext()
                })

              nextPendingIdx = -1
              for (let i = currentIndex; i < total; i++) {
                if (nextBatch.files[i].status === 'pending') {
                  nextPendingIdx = i
                  break
                }
              }
            }
          }
          launchNext()
        })

        const retryableFiles = nextBatch.files.filter(f => f.status === 'error' && (f.retries || 0) < 2 && f.error !== 'Session expirée')
        if (retryableFiles.length > 0 && !sessionExpired) {
          retryableFiles.forEach(f => {
            f.status = 'pending'
            f.error = null
            f.progress = 0
            f.retries = (f.retries || 0) + 1
          })
        } else {
          batchFinished = true
        }
      }

      const finalErrors = nextBatch.files.some(f => f.status === 'error')
      nextBatch.status = finalErrors ? 'done_with_errors' : 'done'

      if (sessionExpired) {
        this.isProcessing = false
        return
      }

      await this._processNext()
    },

    clearDone() {
      this.batches = this.batches.filter(b => b.status === 'pending' || b.status === 'processing')
    },

    cancelFile(batchId, fileId) {
      const batch = this.batches.find(b => b.id === batchId)
      if (!batch || batch.status === 'processing') return
      const fileIdx = batch.files.findIndex(f => f.id === fileId)
      if (fileIdx > -1) batch.files.splice(fileIdx, 1)
      if (batch.files.length === 0) {
        this.batches = this.batches.filter(b => b.id !== batchId)
      }
    },

    cancelBatch(batchId) {
      const batch = this.batches.find(b => b.id === batchId)
      if (!batch || batch.status === 'processing') return
      this.batches = this.batches.filter(b => b.id !== batchId)
    }
  }
})
