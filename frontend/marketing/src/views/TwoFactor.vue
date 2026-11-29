<script setup>
import TwoFactorSettings from '../components/TwoFactorSettings.vue'
</script>

<template>
  <div class="head"><h1>Two-step verification</h1></div>
  <p class="intro">After your password, you also enter a code. Even if someone learns your password they cannot sign in as you. Choose an authenticator app, or email and text message codes (one or both). Keep your recovery codes safe so you are never locked out.</p>
  <TwoFactorSettings />
</template>
