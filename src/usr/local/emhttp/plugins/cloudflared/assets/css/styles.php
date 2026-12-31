<?php header('Content-Type: text/css'); ?>
/* Theme-friendly styles for Unraid light and dark themes */
.cloudflared-container {
    margin: 20px auto;
    max-width: 1200px;
}

.status-section {
    background-color: rgba(128, 128, 128, 0.1);
    border: 1px solid rgba(128, 128, 128, 0.25);
    border-radius: 4px;
    padding: 15px 20px;
    margin-bottom: 20px;
}

.status-row {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 12px;
}

.quick-actions {
    display: inline-flex;
    gap: 8px;
}

.muted-text {
    opacity: 0.75;
    font-size: 0.9em;
}

.cf-alert {
    padding: 10px 15px;
    border-radius: 4px;
    margin-bottom: 15px;
    font-weight: 500;
}

.cf-alert.info {
    background-color: rgba(33, 150, 243, 0.15);
    border: 1px solid rgba(33, 150, 243, 0.4);
}

.cf-alert.success {
    background-color: rgba(76, 175, 80, 0.15);
    border: 1px solid rgba(76, 175, 80, 0.4);
}

.cf-alert.error {
    background-color: rgba(244, 67, 54, 0.15);
    border: 1px solid rgba(244, 67, 54, 0.4);
}

/* Diagnostic banners */
.cf-banner {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    padding: 12px 16px;
    border-radius: 4px;
    margin-bottom: 15px;
    line-height: 1.5;
}

.cf-banner.warning {
    background-color: rgba(255, 152, 0, 0.15);
    border: 1px solid rgba(255, 152, 0, 0.5);
}

.cf-banner.info {
    background-color: rgba(33, 150, 243, 0.12);
    border: 1px solid rgba(33, 150, 243, 0.35);
}

.cf-banner-body {
    flex: 1;
    min-width: 260px;
}

/* Quick Setup Wizard */
.wizard-card {
    background-color: rgba(128, 128, 128, 0.08);
    border: 1px solid rgba(128, 128, 128, 0.25);
    border-radius: 6px;
    padding: 20px 24px;
    margin-bottom: 24px;
}

.wizard-header {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-start;
    justify-content: space-between;
    gap: 12px;
    margin-bottom: 18px;
    padding-bottom: 12px;
    border-bottom: 1px solid rgba(128, 128, 128, 0.2);
}

.wizard-header h2 {
    margin: 0 0 4px 0;
}

.wizard-step {
    display: flex;
    gap: 16px;
    align-items: flex-start;
    margin-bottom: 20px;
}

.step-badge {
    width: 28px;
    height: 28px;
    min-width: 28px;
    border-radius: 50%;
    background-color: #f15a2c;
    color: #fff;
    font-weight: bold;
    display: flex;
    align-items: center;
    justify-content: center;
    margin-top: 2px;
}

.step-content {
    flex: 1;
}

.step-content h3 {
    margin: 0 0 6px 0;
}

.wizard-inline-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(240px, 1fr));
    gap: 14px;
    margin-top: 8px;
}

.wizard-inline-grid label {
    display: block;
    font-weight: bold;
    margin-bottom: 4px;
}

/* Collapsible advanced settings */
.advanced-section {
    margin-top: 20px;
    padding: 12px 16px;
    background-color: rgba(128, 128, 128, 0.06);
    border: 1px solid rgba(128, 128, 128, 0.2);
    border-radius: 4px;
}

.advanced-section summary {
    cursor: pointer;
    font-weight: bold;
    user-select: none;
}

.token-row {
    display: flex;
    gap: 8px;
    align-items: center;
}

.token-row .input-field {
    flex: 1;
}

/* form styling */
.form-grid {
    display: grid;
    grid-template-columns: 220px 1fr;
    gap: 14px 18px;
    align-items: start;
}

.form-grid label {
    font-weight: bold;
    padding-top: 6px;
}

.form-grid > div {
    line-height: 1.5;
    padding: 4px 0;
}

.help-text {
    opacity: 0.75;
    font-size: 0.9em;
    margin-top: 4px;
}

.form-actions {
    margin-top: 20px;
    display: flex;
    gap: 10px;
}

/* log section styling */
.log-container {
    background-color: #1a1a1a;
    color: #f0f0f0;
    font-family: monospace;
    border-radius: 4px;
    padding: 15px;
    height: 500px;
    overflow-y: auto;
}

.log-toolbar {
    margin-bottom: 15px;
    padding: 10px 15px;
    background-color: rgba(128, 128, 128, 0.1);
    border: 1px solid rgba(128, 128, 128, 0.25);
    border-radius: 4px;
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 12px;
}

.log-filter-input {
    min-width: 220px;
    padding: 5px 8px;
}

.log-line {
    padding: 3px 5px;
    border-bottom: 1px solid #333;
    white-space: pre-wrap;
    font-size: 13px;
    line-height: 1.4;
}

.log-line-error {
    color: #ff8a80;
    background-color: rgba(244, 67, 54, 0.12);
}

.log-line-warn {
    color: #ffd180;
    background-color: rgba(255, 152, 0, 0.1);
}

#cloudflared_settings {
    padding: 10px 5px;
}

.tab-nav {
    margin-bottom: 20px;
    border-bottom: 1px solid rgba(128, 128, 128, 0.3);
}

.tab-nav a {
    display: inline-block;
    padding: 10px 20px;
    text-decoration: none;
    opacity: 0.75;
    border-bottom: 2px solid transparent;
    transition: all 0.2s;
}

.tab-nav a:hover {
    opacity: 1;
}

.tab-nav a.active {
    opacity: 1;
    font-weight: bold;
    border-bottom-color: #f15a2c;
}
