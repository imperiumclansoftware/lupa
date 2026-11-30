{{- define "lupa.fullname" -}}
{{- if contains .Chart.Name .Release.Name -}}
{{- .Release.Name | trunc 63 | trimSuffix "-" -}}
{{- else -}}
{{- printf "%s-%s" .Release.Name .Chart.Name | trunc 63 | trimSuffix "-" -}}
{{- end -}}
{{- end -}}

{{- define "lupa.selectorLabels" -}}
app.kubernetes.io/name: {{ .Chart.Name }}
app.kubernetes.io/instance: {{ .Release.Name }}
{{- end -}}

{{- define "lupa.labels" -}}
{{ include "lupa.selectorLabels" . }}
app.kubernetes.io/version: {{ .Chart.AppVersion | quote }}
app.kubernetes.io/part-of: lupa
app.kubernetes.io/managed-by: {{ .Release.Service }}
helm.sh/chart: {{ printf "%s-%s" .Chart.Name .Chart.Version }}
{{- end -}}

{{- define "lupa.image" -}}
{{ .Values.image.repository }}:{{ .Values.image.tag | default .Chart.AppVersion }}
{{- end -}}

{{/* Conteneur durci : système de fichiers en lecture seule, aucune capacité, sans élévation de privilège */}}
{{- define "lupa.containerSecurityContext" -}}
allowPrivilegeEscalation: false
readOnlyRootFilesystem: true
capabilities:
  drop: ["ALL"]
{{- end -}}

{{/* Sondes sur /healthz ; le démarrage applique les migrations et prépare le cache */}}
{{- define "lupa.probes" -}}
startupProbe:
  httpGet: { path: /healthz, port: http }
  periodSeconds: 5
  failureThreshold: 60
readinessProbe:
  httpGet: { path: /healthz, port: http }
  periodSeconds: 10
livenessProbe:
  httpGet: { path: /healthz, port: http }
  periodSeconds: 20
  failureThreshold: 4
{{- end -}}

{{/* Dossiers en écriture hors du volume : /tmp, /config (Caddy), /app/var (cache Symfony) */}}
{{- define "lupa.scratchMounts" -}}
- { name: tmp, mountPath: /tmp }
- { name: config, mountPath: /config }
- { name: var, mountPath: /app/var }
{{- end -}}

{{- define "lupa.scratchVolumes" -}}
- name: tmp
  emptyDir: {}
- name: config
  emptyDir: {}
- name: var
  emptyDir: {}
{{- end -}}
