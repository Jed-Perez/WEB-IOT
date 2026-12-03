#pragma once

// Local development endpoint. For deployment use an HTTPS hostname,
// paste its trusted root CA below, and set ALLOW_LOCAL_HTTP to false.
const char* API_BASE = "http://192.168.1.29:8080/api";
const bool ALLOW_LOCAL_HTTP = true;
const char* API_ROOT_CA = "";
