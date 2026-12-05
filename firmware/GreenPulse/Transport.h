#pragma once

// Local development endpoint. For deployment use an HTTPS hostname,
// paste its trusted root CA below, and set ALLOW_LOCAL_HTTP to false.
const char* API_BASE =
  "http://10.98.218.204/WEB_IOT/public/api";
const bool ALLOW_LOCAL_HTTP = true;
const char* API_ROOT_CA = "";
