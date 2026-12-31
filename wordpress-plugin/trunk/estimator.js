/* Draws each estimator on the page. Everything runs in the visitor's browser: no cookies, no requests. */
(function () {
function drawEstimator(holder) {
  "use strict";
var script = holder;
if (!script) return;
var framed = script.hasAttribute("data-frame");
// The frame version reads its settings from the address, and only draws inside someone's page.
if (framed && window.top === window.self) {
  document.body.textContent = "This is part of a widget. It shows up when it is placed on a page.";
  return;
}
var query = framed ? new URLSearchParams(location.search) : null;
function opt(name, fallback) {
  var value = query ? query.get(name) : script.getAttribute("data-" + name);
  return value === null || value === "" ? fallback : value;
}
function numberOpt(name, fallback, min, max) {
  var value = Number(opt(name, fallback));
  return isFinite(value) ? Math.min(max, Math.max(min, value)) : fallback;
}
function el(tag, className, text) {
  var node = document.createElement(tag);
  if (className) node.className = className;
  if (text !== undefined) node.textContent = text;
  return node;
}
function luminance(hex) {
  var c = [1, 3, 5].map(function (i) {
    var v = parseInt(hex.slice(i, i + 2), 16) / 255;
    return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4);
  });
  return 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2];
}
function contrast(a, b) {
  var x = luminance(a), y = luminance(b);
  return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05);
}
var dark = opt("theme", "light") === "dark";
var paper = dark ? "#10161e" : "#ffffff";
var ink = dark ? "#eef2f6" : "#10151b";
var accent = opt("accent", "");
if (!/^#[0-9a-f]{6}$/i.test(accent)) accent = dark ? "#3dbe9a" : "#0b7056";
var onAccent = contrast(accent, "#ffffff") >= contrast(accent, "#10151b") ? "#ffffff" : "#10151b";
var accentText = contrast(accent, paper) >= 4.5 ? accent : ink;

function draw(label, css, body) {
  var host = el("div");
  host.setAttribute("role", "region");
  host.setAttribute("aria-label", label);
  var root = host.attachShadow({ mode: "open" });
  var all =
    ":host{all:initial;display:block;font-family:" + (framed ? "system-ui,sans-serif" : "inherit") + ";--paper:" + paper + ";--ink:" + ink +
    ";--muted:" + (dark ? "#a3adba" : "#4a5561") + ";--line:" + (dark ? "#2a3544" : "#d8dfdb") +
    ";--accent:" + accent + ";--on-accent:" + onAccent + ";--accent-text:" + accentText + "}" +
    "*{box-sizing:border-box}.w{background:var(--paper);color:var(--ink);border:1px solid var(--line);padding:20px;font-size:16px;line-height:1.45;text-align:left}" +
    ".title{margin:0 0 14px;font-size:19px;font-weight:650;line-height:1.25}a{color:inherit;text-underline-offset:3px}" +
    ":focus-visible{outline:2px solid var(--accent-text);outline-offset:2px}" +
    ".credit{margin:14px 0 0;font-size:13px;color:var(--muted)}" + css;
  // A style object still works on sites whose security policy refuses inline styles.
  try {
    var sheet = new CSSStyleSheet();
    sheet.replaceSync(all);
    root.adoptedStyleSheets = [sheet];
  } catch (error) {
    root.appendChild(el("style", "", all));
  }
  root.appendChild(body);
  script.parentNode.insertBefore(host, script.nextSibling);
}
function credit(body, lead, path) {
  if (opt("credit", "on") === "off") return;
  var line = el("p", "credit", lead + " ");
  var link = el("a", "", "TekAutomations");
  link.href = "https://tekautomations.com" + path + "?utm_source=widget";
  link.target = "_blank";
  link.rel = "nofollow noopener";
  line.appendChild(link);
  body.appendChild(line);
}

  var plans = opt("plans", "")
    .split("|")
    .map(function (part) {
      var cut = part.lastIndexOf(":");
      return { name: part.slice(0, cut).trim(), price: Number(part.slice(cut + 1)) };
    })
    .filter(function (plan) {
      return plan.name && plan.price > 0 && isFinite(plan.price);
    })
    .slice(0, 4);
  if (!plans.length) return;
  var serverPrice = numberOpt("server", 0, 0, 1e6);
  var minimum = numberOpt("minimum", 0, 0, 1e7);
  var spread = numberOpt("range", 0, 0, 50) / 100;
  var maxUsers = numberOpt("max", 150, 5, 5000);
  var currency = opt("currency", "USD");
  var format;
  try {
    format = new Intl.NumberFormat(undefined, { style: "currency", currency: currency, maximumFractionDigits: 0 });
  } catch (error) {
    format = new Intl.NumberFormat("en-US", { style: "currency", currency: "USD", maximumFractionDigits: 0 });
  }
  var round = function (value) {
    return Math.round(value / 10) * 10;
  };

  var body = el("div", "w");
  body.appendChild(el("p", "title", opt("title", "What would managed IT cost you?")));

  function counter(label, value, max, slider) {
    var row = el("div", "row");
    var caption = el("label", "", label);
    var box = el("input", "num");
    box.type = "number";
    box.min = "0";
    box.max = String(max);
    box.inputMode = "numeric";
    box.value = String(value);
    caption.appendChild(box);
    row.appendChild(caption);
    if (slider) {
      var range = el("input", "range");
      range.type = "range";
      range.min = "1";
      range.max = String(max);
      range.value = String(value);
      range.setAttribute("aria-label", label);
      range.addEventListener("input", function () {
        box.value = range.value;
        update();
      });
      box.addEventListener("input", function () {
        range.value = box.value;
      });
      row.appendChild(range);
    }
    box.addEventListener("input", function () {
      update();
    });
    body.appendChild(row);
    return function () {
      return Math.min(max, Math.max(0, Math.floor(Number(box.value) || 0)));
    };
  }
  var users = counter("People who use a computer", Math.min(25, maxUsers), maxUsers, true);
  var servers = serverPrice ? counter("Servers", 1, 200, false) : function () { return 0; };

  var picked = plans[Math.min(plans.length - 1, 1)];
  if (plans.length > 1) {
    var set = el("fieldset");
    set.appendChild(el("legend", "", "Plan"));
    plans.forEach(function (plan) {
      var choice = el("label", "plan");
      var radio = el("input");
      radio.type = "radio";
      radio.name = "plan";
      radio.checked = plan === picked;
      radio.addEventListener("change", function () {
        picked = plan;
        update();
      });
      choice.appendChild(radio);
      choice.appendChild(el("span", "", plan.name));
      set.appendChild(choice);
    });
    body.appendChild(set);
  }

  var result = el("div", "result");
  result.setAttribute("aria-live", "polite");
  var total = el("p", "total");
  var detail = el("p", "detail");
  result.appendChild(total);
  result.appendChild(detail);
  body.appendChild(result);

  var target = null;
  try {
    target = opt("link", "") ? new URL(opt("link", ""), framed ? document.referrer || undefined : document.baseURI) : null;
  } catch (error) {
    target = null;
  }
  var button = null;
  if (target && /^(https?|mailto|tel):$/.test(target.protocol)) {
    button = el("a", "go", opt("button", "Get a firm quote"));
    if (framed) button.target = "_top";
    body.appendChild(button);
  }
  body.appendChild(el("p", "note", opt("note", "An estimate, not a quote. The final price depends on what you run today.")));
  credit(body, "Estimator by", "/msp-quote-widget/");

  function update() {
    var people = users();
    var machines = servers();
    var raw = people * picked.price + machines * serverPrice;
    var atMinimum = raw < minimum;
    var price = Math.max(raw, minimum);
    var low = atMinimum ? minimum : round(Math.max(price * (1 - spread), minimum));
    var high = atMinimum ? minimum : round(price * (1 + spread));
    var text = !people ? "Enter your headcount" : low === high ? format.format(low) : format.format(low) + " to " + format.format(high);
    total.textContent = text;
    detail.textContent = !people
      ? ""
      : "a month for " + people + (people === 1 ? " person" : " people") +
        (machines ? " and " + machines + (machines === 1 ? " server" : " servers") : "") +
        (plans.length > 1 ? " on " + picked.name : "") +
        (atMinimum ? ". This is our monthly minimum." : ".");
    if (!button) return;
    var link = new URL(target.href);
    if (link.protocol === "mailto:" && people) {
      if (!/[?&]body=/.test(link.href)) {
        link.href += (link.search ? "&" : "?") + "subject=" + encodeURIComponent("Managed IT quote") +
          "&body=" + encodeURIComponent("Your estimator showed " + text + " " + detail.textContent);
      }
    } else if (link.protocol !== "tel:" && link.protocol !== "mailto:" && people) {
      // Lets the contact form on the other side fill itself in.
      link.searchParams.set("users", people);
      if (serverPrice) link.searchParams.set("servers", machines);
      link.searchParams.set("plan", picked.name);
      link.searchParams.set("estimate", text);
    }
    button.href = link.href;
  }
  update();
  draw(
    "Managed IT price estimate",
    ".row{margin:0 0 14px}label{display:flex;justify-content:space-between;align-items:center;gap:12px}" +
      ".num{width:92px;min-height:44px;padding:6px 10px;font:inherit;color:inherit;background:transparent;border:1px solid var(--muted);text-align:right}" +
      ".range{width:100%;height:32px;margin:4px 0 0;accent-color:var(--accent)}" +
      "fieldset{margin:0 0 14px;padding:0;border:0;display:flex;flex-wrap:wrap;gap:8px}legend{padding:0;margin:0 0 6px}" +
      ".plan{flex:1 1 auto;justify-content:flex-start;min-height:44px;padding:8px 12px;gap:8px;border:1px solid var(--line);cursor:pointer}" +
      ".plan input{accent-color:var(--accent);margin:0}.plan:has(input:checked){border-color:var(--accent-text)}" +
      ".result{padding:14px 0 0;border-top:1px solid var(--line)}p{margin:0}.total{font-size:30px;line-height:1.15;font-weight:650;color:var(--accent-text);font-variant-numeric:tabular-nums}" +
      ".detail{color:var(--muted);margin-top:4px}.go{display:block;margin:16px 0 0;padding:12px 16px;background:var(--accent);color:var(--on-accent);text-align:center;text-decoration:none;font-weight:600}" +
      ".note{margin:12px 0 0;font-size:13px;color:var(--muted)}",
    body
  );
}

  window.mspQuoteEstimator = function (holder) {
    if (holder.hasAttribute("data-drawn")) return;
    holder.setAttribute("data-drawn", "");
    drawEstimator(holder);
  };
  function drawAll() {
    document.querySelectorAll(".msp-quote-estimator-settings").forEach(window.mspQuoteEstimator);
  }
  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", drawAll);
  else drawAll();
})();
