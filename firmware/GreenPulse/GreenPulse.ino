
#include <WiFi.h>
#include <HTTPClient.h>
#include <WiFiClientSecure.h>
#include <ArduinoJson.h>
#include <Wire.h>
#include <DHT.h>
#include <OneWire.h>
#include <DallasTemperature.h>
#include <Adafruit_ADS1X15.h>
#include <time.h>
#include <math.h>
#include "secrets.h"
#include "Calibration.h"
#include "Transport.h"
#include "FanPolicyChecks.h"

// ==========================================
// GREENPULSE SMART GREENHOUSE SYSTEM
// ESP32 WEB DASHBOARD INTEGRATION
// ==========================================

const char* FIRMWARE_VERSION = "GreenPulse sensor reliability v3";

// API CONFIGURATION
// Endpoint and trusted CA are configured in Transport.h.

// ==========================================
// HARDWARE CONFIGURATION
// ==========================================

#define DHT_PIN 4
#define DHT_TYPE DHT22
#define DS18B20_PIN 5
#define SDA_PIN 21
#define SCL_PIN 22
#define RELAY_PIN 26

#define RELAY_ON LOW
#define RELAY_OFF HIGH

const int FAN_ACTUATOR_ID = 1;

// ==========================================
// SENSOR CONFIGURATION
// ==========================================

// Keep FALSE for real operation until
// pH and TDS calibration is completed.




// Example placeholders ONLY.
// Replace after proper calibration.




const float PH_DIVIDER = 2.0;

// WARNING:
// Enable only using an isolated test database.
// These are demonstration values, not measurements.

const bool DEMO_MODE = false;

const float DEMO_PH = 6.0;
const float DEMO_TDS = 700.0;

// ==========================================
// TIME INTERVALS
// ==========================================

const unsigned long SENSOR_INTERVAL = 5000;
const unsigned long TELEMETRY_INTERVAL = 15000;
const unsigned long COMMAND_INTERVAL = 3000;
const unsigned long HEARTBEAT_INTERVAL = 30000;
const unsigned long WIFI_RETRY_INTERVAL = 30000;
const unsigned long CONNECTION_TIMEOUT = 15000;

const unsigned long MAX_MANUAL_RUN = 120000;
const unsigned long MIN_COOLDOWN = 15000;

// ==========================================
// SENSOR OBJECTS
// ==========================================

DHT dht(DHT_PIN, DHT_TYPE);

OneWire oneWire(DS18B20_PIN);
DallasTemperature waterSensor(&oneWire);

Adafruit_ADS1115 ads;

bool adsReady = false;

// ==========================================
// SHARED SYSTEM STATE
// ==========================================

struct SystemState {
  float airTemp = NAN;
  float humidity = NAN;
  float waterTemp = NAN;
  float phVoltage = NAN;
  float tdsVoltage = NAN;
  float phValue = NAN;
  float tdsValue = NAN;

  float tempLow = 18.0;
  float tempHigh = 24.0;

  bool fanOn = false;
  bool autoMode = true;
  bool apiOnline = false;
  bool thresholdsKnown = false;
  unsigned long lastSensorSample = 0;

  unsigned long lastApiContact = 0;
  unsigned long manualStarted = 0;
  unsigned long manualDuration = MAX_MANUAL_RUN;

  unsigned long lastFanOff = 0;
  unsigned long cooldown = MIN_COOLDOWN;

  unsigned long stateVersion = 0;
};

SystemState state;

SemaphoreHandle_t stateMutex;

unsigned long lastSensorRead = 0;
unsigned long lastDisplay = 0;

// Commands received from API
struct FanCommand {
  long id;
  bool automatic;
  bool on;
  unsigned long duration;
  unsigned long cooldown;
  unsigned long validUntil;
};

// Result returned by local controller
struct CommandResult {
  long id;
  bool applied;
  bool on;
};

QueueHandle_t commandQueue;
QueueHandle_t resultQueue;

long lastProcessedCommand = 0;
bool lastCommandResult = false;

// ==========================================
// SHARED STATE SNAPSHOT
// ==========================================

SystemState getState() {
  xSemaphoreTake(stateMutex, portMAX_DELAY);
  SystemState copy = state;
  xSemaphoreGive(stateMutex);

  return copy;
}

// ==========================================
// FAN CONTROL
// ==========================================

// Called while stateMutex is held.

void setFanLocked(bool on) {

  if (state.fanOn == on) {
    return;
  }

  digitalWrite(RELAY_PIN,
               on ? RELAY_ON : RELAY_OFF);

  state.fanOn = on;
  state.stateVersion++;

  if (!on) {
    state.lastFanOff = millis();
  }

  Serial.print("FAN STATE CHANGED: ");
  Serial.println(on ? "ON" : "OFF");
}

bool cooldownFinishedLocked() {
  return millis() - state.lastFanOff >=
         state.cooldown;
}

void automaticControlLocked() {
  const FanDecision next = decideFan(state.fanOn, true, state.apiOnline,
    state.lastSensorSample != 0 && millis() - state.lastSensorSample < 15000,
    state.thresholdsKnown, state.airTemp, state.tempLow, state.tempHigh,
    cooldownFinishedLocked(), false);
  setFanLocked(next.on);
}

// ==========================================
// PH AND TDS CONVERSION
// ==========================================

float calculatePH(float voltage) {

  if (!PH_CALIBRATED || !isfinite(PH_SLOPE) || PH_SLOPE == 0 || !isfinite(PH_OFFSET) || !isfinite(voltage)) {
    return NAN;
  }

  float ph = PH_SLOPE * voltage + PH_OFFSET;

  if (ph < 0 || ph > 14) {
    return NAN;
  }

  return ph;
}

float calculateTDS(float voltage,
                   float temperature) {

  if (!TDS_CALIBRATED || !isfinite(TDS_K) || TDS_K <= 0 ||
      !isfinite(voltage) ||
      !isfinite(temperature) ||
      voltage < 0 ||
      temperature < 0 ||
      temperature > 50) {

    return NAN;
  }

  float compensation =
    1.0 + 0.02 * (temperature - 25.0);

  float ec =
      133.42 * voltage * voltage * voltage
    - 255.86 * voltage * voltage
    + 857.39 * voltage;

  float tds =
    (ec * TDS_K / compensation) * 0.5;

  if (tds < 0 || tds > 10000) {
    return NAN;
  }

  return tds;
}

// ==========================================
// READ ADS1115
// ==========================================

float readAverageVoltage(int channel) {

  float total = 0;

  for (int i = 0; i < 10; i++) {

    int16_t raw =
      ads.readADC_SingleEnded(channel);

    total += ads.computeVolts(raw);
  }

  return total / 10.0;
}

// ==========================================
// READ ALL SENSORS
// ==========================================

void readSensors() {

  float air = dht.readTemperature();
  float hum = dht.readHumidity();

  if (isnan(air) || air < -40 || air > 80) {
    air = NAN;
  }

  if (isnan(hum) || hum < 0 || hum > 100) {
    hum = NAN;
  }

  // Non-blocking DS18B20 conversion:
  // read previous conversion and start next.

  float water = waterSensor.getTempCByIndex(0);

  waterSensor.requestTemperatures();

  if (water == DEVICE_DISCONNECTED_C ||
      water < -55 || water > 125) {

    water = NAN;
  }

  float phV = NAN;
  float tdsV = NAN;

  Wire.beginTransmission(0x48);

  bool connected =
    Wire.endTransmission() == 0;

  if (!connected) {
    adsReady = false;
  }

  if (!adsReady && connected) {

    adsReady = ads.begin(0x48);

    if (adsReady) {
      ads.setGain(GAIN_ONE);
    }
  }

  if (adsReady) {

    phV = readAverageVoltage(0) * PH_DIVIDER;
    tdsV = readAverageVoltage(1);

    if (phV < 0 || phV > 5.2) {
      phV = NAN;
    }

    if (tdsV < 0 || tdsV > 3.3) {
      tdsV = NAN;
    }
  }

  xSemaphoreTake(stateMutex, portMAX_DELAY);

  state.airTemp = air;
  state.humidity = hum;
  state.waterTemp = water;
  state.phVoltage = phV;
  state.tdsVoltage = tdsV;

  state.phValue = calculatePH(phV);
  state.tdsValue = calculateTDS(tdsV, water);
  state.lastSensorSample = millis();

  xSemaphoreGive(stateMutex);
}

// ==========================================
// LOCAL SAFETY CONTROL
// ==========================================

// Separate task so HTTP requests do not block
// the manual relay timer.

void safetyTask(void* parameter) {

  for (;;) {

    xSemaphoreTake(stateMutex, portMAX_DELAY);

    bool connectionLost =
      !state.apiOnline ||
      WiFi.status() != WL_CONNECTED ||
      millis() - state.lastApiContact >=
      CONNECTION_TIMEOUT;

    if (connectionLost) state.apiOnline = false;
    const FanDecision next = decideFan(state.fanOn, state.autoMode, !connectionLost,
      state.lastSensorSample != 0 && millis() - state.lastSensorSample < 15000,
      state.thresholdsKnown, state.airTemp, state.tempLow, state.tempHigh,
      cooldownFinishedLocked(), millis() - state.manualStarted >= state.manualDuration);
    setFanLocked(next.on);
    if (state.autoMode != next.automatic) {
      state.autoMode = next.automatic;
      state.stateVersion++;
    }

    // Apply queued dashboard commands.
    FanCommand command;

    if (xQueueReceive(commandQueue,
                      &command, 0) == pdTRUE) {

      CommandResult result;

      result.id = command.id;
      result.applied = false;
      result.on = state.fanOn;

      bool expired =
        (int32_t)(millis() -
                  command.validUntil) >= 0;

      if (!connectionLost && !expired) {

        if (command.id == lastProcessedCommand) {

          // Retry acknowledgement without
          // restarting the manual timer.
          result.applied = true;
          result.on = lastCommandResult;

        } else {

          if (command.cooldown >= MIN_COOLDOWN) {
            state.cooldown = command.cooldown;
          }

          if (command.automatic) {

            state.autoMode = true;
            state.stateVersion++;

            automaticControlLocked();

            result.applied = true;

          } else if (!command.on) {

            state.autoMode = false;
            state.stateVersion++;

            setFanLocked(false);

            result.applied = true;

          } else if (!state.fanOn &&
                     cooldownFinishedLocked() &&
                     command.duration > 0 &&
                     state.thresholdsKnown && isfinite(state.airTemp) &&
                     state.lastSensorSample != 0 &&
                     millis() - state.lastSensorSample < 15000) {

            state.autoMode = false;
            state.stateVersion++;

            state.manualStarted = millis();

            state.manualDuration =
              min(command.duration,
                  MAX_MANUAL_RUN);

            setFanLocked(true);

            result.applied = true;
          }

          if (result.applied) {

            lastProcessedCommand = command.id;
            lastCommandResult = state.fanOn;

            result.on = state.fanOn;
          }
        }
      }

      xQueueOverwrite(resultQueue, &result);
    }

    xSemaphoreGive(stateMutex);

    vTaskDelay(pdMS_TO_TICKS(50));
  }
}

// ==========================================
// HTTP API REQUEST
// ==========================================

int apiRequest(const char* method,
               const char* path,
               const String& body,
               String& response) {

  response = "";

  if (WiFi.status() != WL_CONNECTED) {
    return -1;
  }

  WiFiClient client;
  WiFiClientSecure secureClient;
  HTTPClient http;

  String url = String(API_BASE) + path;

  bool started = false;
  if (url.startsWith("https://")) {
    if (!API_ROOT_CA[0] || time(nullptr) < 1700000000) {
      Serial.println("[TLS] Trusted CA and synchronized clock required.");
      return -1;
    }
    secureClient.setCACert(API_ROOT_CA);
    started = http.begin(secureClient, url);
  } else if (url.startsWith("http://") && ALLOW_LOCAL_HTTP) {
    started = http.begin(client, url);
  }
  if (!started) {
    return -1;
  }

  http.setConnectTimeout(2500);
  http.setTimeout(2500);

  http.addHeader(
    "Authorization",
    String("Bearer ") + DEVICE_KEY
  );

  http.addHeader(
    "Accept",
    "application/json"
  );

  int code;

  if (strcmp(method, "POST") == 0) {

    http.addHeader(
      "Content-Type",
      "application/json"
    );

    code = http.POST(body);

  } else {

    code = http.GET();
  }

  if (code > 0) {
    response = http.getString();
  }

  http.end();

  Serial.print("[API] ");
  Serial.print(method);
  Serial.print(" ");
  Serial.print(path);
  Serial.print(" -> ");
  Serial.println(code);

  if (code >= 200 && code < 300) {

    xSemaphoreTake(stateMutex, portMAX_DELAY);

    state.apiOnline = true;
    state.lastApiContact = millis();

    xSemaphoreGive(stateMutex);

  } else {

    Serial.println(response);

    if (code == 401 || code == 403) {

      xSemaphoreTake(stateMutex, portMAX_DELAY);
      state.apiOnline = false;
      xSemaphoreGive(stateMutex);
    }
  }

  return code;
}

// ==========================================
// SEND SENSOR TELEMETRY
// ==========================================

void sendTelemetry() {
  SystemState s = getState();
  if (!s.lastSensorSample || millis() - s.lastSensorSample >= 15000) {
    Serial.println("[TELEMETRY] Sensor sample stale; waiting for a fresh acquisition.");
    return;
  }
  JsonDocument doc;
  int available = 0;

  // Missing or uncalibrated sensors are explicitly unknown, never fake zeros.
  auto addReading = [&](const char* key, float value, float low, float high) {
    doc[key] = nullptr;
    if (isfinite(value) && value >= low && value <= high) {
      doc[key] = value;
      available++;
    }
  };

  addReading("temperature", s.airTemp, -40, 85);
  addReading("humidity", s.humidity, 0, 100);
  addReading("water_temperature", s.waterTemp, 0, 50);
  addReading("ph", DEMO_MODE ? DEMO_PH : s.phValue, 0, 14);
  addReading("tds", DEMO_MODE ? DEMO_TDS : s.tdsValue, 0, 10000);
  // Upload the measured signals even when pH/ppm conversion is not calibrated.
  addReading("ph_voltage", s.phVoltage, 0, 5.2);
  addReading("tds_voltage", s.tdsVoltage, 0, 3.3);
  if (!DEMO_MODE) {
    doc["diagnostics"]["ph"]["calibrated"] = PH_CALIBRATED && PH_SLOPE != 0 && isfinite(PH_SLOPE) && isfinite(PH_OFFSET);
    doc["diagnostics"]["tds"]["calibrated"] = TDS_CALIBRATED && TDS_K > 0 && isfinite(TDS_K);
    if (PH_CALIBRATED_AT[0]) doc["diagnostics"]["ph"]["calibrated_at"] = PH_CALIBRATED_AT;
    if (TDS_CALIBRATED_AT[0]) doc["diagnostics"]["tds"]["calibrated_at"] = TDS_CALIBRATED_AT;
  }

  if (available == 0) {
    Serial.println("[TELEMETRY] No valid readings yet; upload skipped.");
    return;
  }
  if (DEMO_MODE) Serial.println("WARNING: DEMONSTRATION TELEMETRY");

  String body;
  serializeJson(doc, body);
  Serial.print("[TELEMETRY] Payload: ");
  Serial.println(body);

  String response;
  int code = apiRequest("POST", "/device/telemetry", body, response);
  if (code == 201) {
    Serial.print("[TELEMETRY] Saved available measurements: ");
    Serial.println(available);
  } else {
    Serial.println("[TELEMETRY] Upload failed; check HTTP status and response above.");
  }
}

// ==========================================
// REPORT ACTUATOR STATE
// ==========================================

bool reportFanState(SystemState s) {

  JsonDocument doc;

  doc["id"] = FAN_ACTUATOR_ID;

  doc["mode"] =
    s.autoMode ? "auto" : "manual";

  doc["on"] = s.fanOn;

  String body;
  serializeJson(doc, body);

  String response;

  int code = apiRequest(
    "POST",
    "/device/state",
    body,
    response
  );

  return code >= 200 && code < 300;
}

// ==========================================
// ACKNOWLEDGE COMMAND
// ==========================================

int acknowledgeCommand(long id, bool on) {

  JsonDocument doc;

  doc["id"] = id;
  doc["on"] = on;

  String body;
  serializeJson(doc, body);

  String response;

  return apiRequest(
    "POST",
    "/device/commands/ack",
    body,
    response
  );
}

// ==========================================
// CONVERT SERVER UTC TIMESTAMP
// ==========================================

time_t parseUTC(const char* value) {

  if (!value || strlen(value) < 19) {
    return 0;
  }

  int y, month, d, h, minute, second;
  char separator;

  if (sscanf(value,
      "%d-%d-%d%c%d:%d:%d",
      &y, &month, &d, &separator,
      &h, &minute, &second) != 7) {

    return 0;
  }

  struct tm t = {};

  t.tm_year = y - 1900;
  t.tm_mon = month - 1;
  t.tm_mday = d;
  t.tm_hour = h;
  t.tm_min = minute;
  t.tm_sec = second;
  t.tm_isdst = 0;

  return mktime(&t);
}

// ==========================================
// POLL DASHBOARD COMMANDS
// ==========================================

void pollCommands() {

  String response;

  unsigned long requestStarted = millis();

  int code = apiRequest(
    "GET",
    "/device/commands",
    "",
    response
  );

  if (code != 200) {
    return;
  }

  JsonDocument doc;

  DeserializationError error =
    deserializeJson(doc, response);

  if (error) {

    Serial.println(
      "[COMMAND] Invalid JSON response."
    );

    return;
  }

  // Update dashboard temperature thresholds.

  for (JsonObject threshold :
       doc["thresholds"].as<JsonArray>()) {

    const char* key =
      threshold["key"] | "";

    if (strcmp(key, "temperature") == 0) {

      float low = threshold["low"].as<float>();
      float high = threshold["high"].as<float>();

      if (low >= 10 &&
          high <= 40 &&
          low < high) {

        xSemaphoreTake(
          stateMutex, portMAX_DELAY
        );

        state.tempLow = low;
        state.tempHigh = high;
        state.thresholdsKnown = true;

        xSemaphoreGive(stateMutex);
      }
    }
  }

  const char* serverTime =
    doc["server_time"] | "";

  time_t serverEpoch = parseUTC(serverTime);

  if (serverEpoch <= 0) {
    return;
  }

  // Handle commands for cooling fan only.

  for (JsonObject item :
       doc["commands"].as<JsonArray>()) {

    int actuatorId =
      item["actuator_id"].as<int>();

    if (actuatorId != FAN_ACTUATOR_ID) {

      Serial.println(
        "[COMMAND] Unsupported actuator ignored."
      );

      continue;
    }

    long id = item["id"].as<long>();

    if (id <= 0) {
      continue;
    }

    const char* mode = item["mode"] | "";

    if (strcmp(mode, "auto") != 0 &&
        strcmp(mode, "manual") != 0) {
      continue;
    }

    int desired = item["desired_on"].as<int>();

    if (desired != 0 && desired != 1) {
      continue;
    }

    time_t expires = parseUTC(
      item["expires_at"] | ""
    );

    long remaining =
      (long)(expires - serverEpoch);

    // Leave a conservative time margin for
    // transport and acknowledgement.

    long validMs =
      remaining * 1000L
      - (millis() - requestStarted)
      - 6000L;

    if (remaining <= 0 || validMs <= 0) {

      Serial.println(
        "[COMMAND] Expired or too close to expiry."
      );

      continue;
    }

    FanCommand command;

    command.id = id;

    command.automatic =
      strcmp(mode, "auto") == 0;

    command.on = desired == 1;

    long duration =
      item["duration_seconds"].as<long>();

    long cooldown =
      item["cooldown_seconds"].as<long>();

    command.duration =
      constrain(duration, 0L, 120L) * 1000UL;

    command.cooldown =
      constrain(cooldown, 15L, 3600L) * 1000UL;

    command.validUntil = millis() + validMs;

    // Send command to local safety controller.

    xQueueReset(resultQueue);

    if (xQueueSend(commandQueue,
                   &command,
                   pdMS_TO_TICKS(100)) != pdTRUE) {

      continue;
    }

    CommandResult result;

    if (xQueueReceive(
        resultQueue,
        &result,
        pdMS_TO_TICKS(500)) != pdTRUE) {

      continue;
    }

    if (result.id != id || !result.applied) {

      Serial.println(
        "[COMMAND] Not applied: safety restriction."
      );

      continue;
    }

    int ack = acknowledgeCommand(
      result.id,
      result.on
    );

    if (ack == 200) {

      Serial.print("[COMMAND] Acknowledged ID: ");
      Serial.println(result.id);

    } else if (ack == 409 ||
               ack == 401 ||
               ack == 403 ||
               ack == 404) {

      // Server rejected command.
      // Stop and recover through next valid poll.

      xSemaphoreTake(
        stateMutex, portMAX_DELAY
      );

      state.apiOnline = false;

      xSemaphoreGive(stateMutex);
    }
  }
}

// ==========================================
// WIFI AND NETWORK TASK
// ==========================================

void networkTask(void* parameter) {

  unsigned long lastPoll = 0;
  unsigned long lastTelemetry = 0;
  unsigned long lastHeartbeat = 0;
  unsigned long lastRetry = 0;
  unsigned long reportedVersion = 0;

  bool firstConnection = true;
  bool connectionAttempted = false;

  for (;;) {

    unsigned long now = millis();

    if (WiFi.status() != WL_CONNECTED) {

      xSemaphoreTake(
        stateMutex, portMAX_DELAY
      );

      state.apiOnline = false;

      xSemaphoreGive(stateMutex);

      firstConnection = true;

      if (!connectionAttempted ||
          now - lastRetry >=
          WIFI_RETRY_INTERVAL) {

        connectionAttempted = true;
        lastRetry = now;

        WiFi.disconnect();

        vTaskDelay(pdMS_TO_TICKS(500));

        Serial.print("Connecting WiFi: ");
        Serial.println(WIFI_SSID);

        WiFi.begin(
          WIFI_SSID,
          WIFI_PASSWORD
        );
      }

    } else {

      if (firstConnection) {

        Serial.println("WIFI CONNECTED!");

        Serial.print("ESP32 IP: ");
        Serial.println(WiFi.localIP());

        firstConnection = false;
        configTime(0, 0, "pool.ntp.org", "time.google.com");

        pollCommands();

        lastPoll = millis();
      }

      if (millis() - lastPoll >=
          COMMAND_INTERVAL) {

        lastPoll = millis();
        pollCommands();
      }

      SystemState snapshot = getState();

      if (snapshot.apiOnline) {

        if (millis() - lastTelemetry >=
            TELEMETRY_INTERVAL) {

          lastTelemetry = millis();

          sendTelemetry();
        }

        snapshot = getState();

        if (millis() - lastHeartbeat >=
            HEARTBEAT_INTERVAL ||
            snapshot.stateVersion !=
            reportedVersion) {

          if (reportFanState(snapshot)) {

            reportedVersion =
              snapshot.stateVersion;

            lastHeartbeat = millis();
          }
        }
      }
    }

    vTaskDelay(pdMS_TO_TICKS(250));
  }
}

// ==========================================
// SERIAL MONITOR DISPLAY
// ==========================================

void printValue(const char* label,
                float value,
                const char* unit) {

  Serial.print(label);

  if (isnan(value)) {

    Serial.println("UNAVAILABLE");

  } else {

    Serial.print(value, 2);
    Serial.print(" ");
    Serial.println(unit);
  }
}

void displayStatus() {

  SystemState s = getState();

  Serial.println();
  Serial.println("==================================");
  Serial.println(" GREENPULSE SMART GREENHOUSE");
  Serial.println("==================================");

  Serial.println(" NETWORK STATUS");

  Serial.print("WiFi: ");
  Serial.println(
    WiFi.status() == WL_CONNECTED
      ? "CONNECTED" : "DISCONNECTED"
  );

  Serial.print("API: ");
  Serial.println(
    s.apiOnline ? "ONLINE" : "OFFLINE"
  );

  Serial.print("ESP32 IP: ");
  Serial.println(WiFi.localIP());

  if (WiFi.status() == WL_CONNECTED) {

    Serial.print("WiFi Signal: ");
    Serial.print(WiFi.RSSI());
    Serial.println(" dBm");
  }

  Serial.println("----------------------------------");
  Serial.println(" SENSOR READINGS");

  printValue("Air Temperature: ",
             s.airTemp, "C");

  printValue("Humidity: ",
             s.humidity, "%");

  printValue("Water Temperature: ",
             s.waterTemp, "C");

  printValue("pH Original Voltage: ",
             s.phVoltage, "V");

  printValue("TDS Voltage: ",
             s.tdsVoltage, "V");

  if (PH_CALIBRATED) {

    printValue("pH: ", s.phValue, "");

  } else {

    Serial.println("pH: NOT CALIBRATED");
  }

  if (TDS_CALIBRATED) {

    printValue("TDS: ", s.tdsValue, "ppm");

  } else {

    Serial.println("TDS: NOT CALIBRATED");
  }

  Serial.println("----------------------------------");
  Serial.println(" COOLING FAN");

  Serial.print("Mode: ");
  Serial.println(
    s.autoMode ? "AUTOMATIC" : "MANUAL"
  );

  Serial.print("Fan: ");
  Serial.println(s.fanOn ? "ON" : "OFF");

  printValue("Fan ON threshold: ",
             s.tempHigh, "C");

  printValue("Fan OFF threshold: ",
             s.tempLow, "C");

  if (!s.autoMode && s.fanOn) {

    unsigned long elapsed =
      millis() - s.manualStarted;

    unsigned long remaining =
      elapsed < s.manualDuration
        ? s.manualDuration - elapsed
        : 0;

    Serial.print("Manual time remaining: ");
    Serial.print(remaining / 1000);
    Serial.println(" seconds");
  }

  Serial.println("----------------------------------");

  Serial.print("Telemetry Mode: ");

  if (DEMO_MODE) {

    Serial.println("DEMONSTRATION VALUES");

  } else if (!PH_CALIBRATED ||
             !TDS_CALIBRATED) {

    Serial.println("LIVE READINGS + RAW pH/TDS VOLTAGES");

  } else {

    Serial.println("LIVE SENSOR DATA");
  }

  Serial.print("System Uptime: ");
  Serial.print(millis() / 1000);
  Serial.println(" seconds");

  Serial.println("==================================");
}

// ==========================================
// SETUP
// ==========================================

void setup() {

  Serial.begin(115200);

  // Set cooling relay to OFF.

  digitalWrite(RELAY_PIN, RELAY_OFF);
  pinMode(RELAY_PIN, OUTPUT);

  delay(1000);

  Serial.println();
  Serial.println("==================================");
  Serial.println(" GREENPULSE ESP32 INITIALIZING");
  Serial.println("==================================");
  Serial.print("Firmware: ");
  Serial.println(FIRMWARE_VERSION);
  Serial.print("API target: ");
  Serial.println(API_BASE);

  // UTC timestamps used by Device API.

  setenv("TZ", "UTC0", 1);
  tzset();

  stateMutex = xSemaphoreCreateMutex();

  commandQueue =
    xQueueCreate(1, sizeof(FanCommand));

  resultQueue =
    xQueueCreate(1, sizeof(CommandResult));

  if (!stateMutex ||
      !commandQueue ||
      !resultQueue) {

    Serial.println("ERROR: Task initialization");

    while (true) {
      delay(1000);
    }
  }

  state.lastFanOff = millis();

  // DHT22 initialization

  dht.begin();

  // DS18B20 initialization

  waterSensor.begin();

  waterSensor.setWaitForConversion(false);

  waterSensor.requestTemperatures();

  // ADS1115 initialization

  Wire.begin(SDA_PIN, SCL_PIN);

  Wire.setClock(100000);
  Wire.setTimeOut(50);

  adsReady = ads.begin(0x48);

  if (adsReady) {

    ads.setGain(GAIN_ONE);

    Serial.println("ADS1115: CONNECTED");

  } else {

    Serial.println("ADS1115: NOT DETECTED");
  }

  // WiFi initialization

  WiFi.mode(WIFI_STA);
  WiFi.setAutoReconnect(false);
  WiFi.setSleep(false);

  // Start independent control and network tasks

  BaseType_t safetyOK =
    xTaskCreatePinnedToCore(
      safetyTask,
      "FanSafety",
      4096,
      NULL,
      3,
      NULL,
      1
    );

  if (safetyOK != pdPASS) {

    digitalWrite(RELAY_PIN, RELAY_OFF);

    Serial.println("Safety task failed.");

    while (true) {
      delay(1000);
    }
  }

  BaseType_t networkOK =
    xTaskCreatePinnedToCore(
      networkTask,
      "GreenPulseNetwork",
      12288,
      NULL,
      1,
      NULL,
      0
    );

  if (networkOK != pdPASS) {

    Serial.println("Network task failed.");

    while (true) {
      delay(1000);
    }
  }

  delay(2000);

  readSensors();

  lastSensorRead = millis();

  displayStatus();

  lastDisplay = millis();

  Serial.println("GREENPULSE SYSTEM READY");
}

// ==========================================
// MAIN LOOP
// ==========================================

void loop() {

  unsigned long now = millis();

  if (now - lastSensorRead >=
      SENSOR_INTERVAL) {

    lastSensorRead = now;

    readSensors();
  }

  if (now - lastDisplay >= 5000) {

    lastDisplay = now;

    displayStatus();
  }

  delay(20);
}
