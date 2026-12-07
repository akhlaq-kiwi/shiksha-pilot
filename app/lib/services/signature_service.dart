import 'dart:async';
import 'dart:convert';
import 'dart:io';
import 'dart:math' as math;
import 'dart:typed_data';
import 'dart:ui' as ui;
import 'package:school_hub/services/http_service.dart' as http;

class SignatureService {
  final String baseUrl;
  final String token;

  SignatureService({required this.baseUrl, required this.token});

  String get _cleanBaseUrl => baseUrl.replaceAll(RegExp(r'/+$'), '');

  Map<String, String> get _authHeaders => {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        'Authorization': 'Bearer $token',
      };

  Future<Map<String, dynamic>> fetchCurrentSignature() async {
    final uri = Uri.parse('$_cleanBaseUrl/api/auth/signature');
    final response = await http.get(uri, headers: _authHeaders);
    final decoded = http.decodeJson(response, fallbackError: 'Failed to load signature');
    if (response.statusCode >= 200 && response.statusCode < 300) {
      final data = decoded['data'];
      if (data is Map) {
        return Map<String, dynamic>.from(data);
      }
      return {};
    }
    throw Exception(http.extractErrorMessage(response, fallback: 'Failed to load signature'));
  }

  Future<Map<String, dynamic>> extractSignature(File imageFile) async {
    try {
      final uri = Uri.parse('$_cleanBaseUrl/api/auth/signature/extract');
      final request = http.MultipartRequest('POST', uri);
      request.headers['Authorization'] = 'Bearer $token';
      request.headers['Accept'] = 'application/json';
      request.files.add(
        await http.MultipartFile.fromPath(
          'signature',
          imageFile.path,
          filename: imageFile.path.split(Platform.pathSeparator).last,
        ),
      );

      final response = await http.sendMultipart(request, timeout: const Duration(seconds: 45));
      final decoded = http.decodeJson(response, fallbackError: 'Failed to extract signature');
      if (response.statusCode >= 200 && response.statusCode < 300) {
        final data = decoded['data'];
        if (data is Map) {
          return Map<String, dynamic>.from(data);
        }
        return {};
      }
      final errMsg = http.extractErrorMessage(response, fallback: 'Failed to extract handwritten signature');
      if (errMsg.toLowerCase().contains('image processing library is unavailable')) {
        return _extractLocallyWithDartUi(imageFile);
      }
      throw Exception(errMsg);
    } catch (e) {
      if (e.toString().toLowerCase().contains('image processing library is unavailable')) {
        return _extractLocallyWithDartUi(imageFile);
      }
      rethrow;
    }
  }

  /// On-device fallback extractor using Flutter's Skia `dart:ui` codec when
  /// the PHP server lacks the GD extension.
  Future<Map<String, dynamic>> _extractLocallyWithDartUi(File imageFile) async {
    final rawBytes = await imageFile.readAsBytes();
    final ui.ImmutableBuffer buffer = await ui.ImmutableBuffer.fromUint8List(rawBytes);
    final ui.ImageDescriptor descriptor = await ui.ImageDescriptor.encoded(buffer);
    final int origW = descriptor.width;
    final int origH = descriptor.height;
    final int maxOrig = math.max(origW, origH);
    final ui.Codec codec = maxOrig > 1500
        ? await descriptor.instantiateCodec(
            targetWidth: (origW * (1500.0 / maxOrig)).round().clamp(1, 1500),
            targetHeight: (origH * (1500.0 / maxOrig)).round().clamp(1, 1500),
          )
        : await descriptor.instantiateCodec();
    final frame = await codec.getNextFrame();
    final img = frame.image;
    final int w = img.width;
    final int h = img.height;

    final byteData = await img.toByteData(format: ui.ImageByteFormat.rawRgba);
    if (byteData == null) {
      throw Exception('Unable to decode image pixels.');
    }
    final Uint8List rgba = byteData.buffer.asUint8List();

    final int gridX = math.max(1, math.min(16, (w / 48).ceil()));
    final int gridY = math.max(1, math.min(16, (h / 48).ceil()));
    final int cellW = math.max(1, (w / gridX).ceil());
    final int cellH = math.max(1, (h / gridY).ceil());
    final List<List<double>> cellBgLum = List.generate(gridY, (_) => List.filled(gridX, 245.0));

    final List<double> allSamples = [];
    int transparentSampleCount = 0;
    int totalSampleCount = 0;

    for (int gy = 0; gy < gridY; gy++) {
      for (int gx = 0; gx < gridX; gx++) {
        final int x0 = gx * cellW;
        final int y0 = gy * cellH;
        final int x1 = math.min(w, x0 + cellW);
        final int y1 = math.min(h, y0 + cellH);
        final int step = math.max(1, (math.min(cellW, cellH) / 10).floor());
        final List<double> samples = [];
        for (int y = y0; y < y1; y += step) {
          for (int x = x0; x < x1; x += step) {
            totalSampleCount++;
            final int off = (y * w + x) * 4;
            if (rgba[off + 3] < 40) {
              transparentSampleCount++;
              continue;
            }
            final double lum = rgba[off] * 0.299 + rgba[off + 1] * 0.587 + rgba[off + 2] * 0.114;
            samples.add(lum);
            allSamples.add(lum);
          }
        }
        if (samples.isNotEmpty) {
          samples.sort();
          cellBgLum[gy][gx] = samples[math.min(samples.length - 1, (samples.length * 0.85).floor())];
        }
      }
    }

    double globalPaperLum = 245.0;
    if (allSamples.isNotEmpty) {
      allSamples.sort();
      globalPaperLum = math.max(
        140.0,
        allSamples[math.min(allSamples.length - 1, (allSamples.length * 0.85).floor())],
      );
    }
    final double minValidCellLum = math.max(125.0, globalPaperLum * 0.72);
    for (int gy = 0; gy < gridY; gy++) {
      for (int gx = 0; gx < gridX; gx++) {
        if (cellBgLum[gy][gx] < minValidCellLum) {
          cellBgLum[gy][gx] = globalPaperLum;
        }
      }
    }

    final bool hasAlphaBackground = totalSampleCount > 0 && (transparentSampleCount / totalSampleCount) >= 0.05;
    final int totalPixels = w * h;
    final Uint8List mask = Uint8List(totalPixels);
    final Uint8List out = Uint8List(totalPixels * 4);

    for (int y = 0; y < h; y++) {
      final double fy = (y + 0.5) / cellH - 0.5;
      final int gy0 = fy.floor().clamp(0, gridY - 1);
      final int gy1 = (gy0 + 1).clamp(0, gridY - 1);
      final double ty = (fy - gy0).clamp(0.0, 1.0);

      for (int x = 0; x < w; x++) {
        final int pxIdx = y * w + x;
        final int off = pxIdx * 4;
        final int a = rgba[off + 3];
        if (a < 15) continue;

        final int r = rgba[off];
        final int g = rgba[off + 1];
        final int b = rgba[off + 2];

        final double fx = (x + 0.5) / cellW - 0.5;
        final int gx0 = fx.floor().clamp(0, gridX - 1);
        final int gx1 = (gx0 + 1).clamp(0, gridX - 1);
        final double tx = (fx - gx0).clamp(0.0, 1.0);

        final double b00 = cellBgLum[gy0][gx0];
        final double b10 = cellBgLum[gy0][gx1];
        final double b01 = cellBgLum[gy1][gx0];
        final double b11 = cellBgLum[gy1][gx1];
        final double localPaperLum = math.max(
          minValidCellLum,
          (b00 * (1 - tx) + b10 * tx) * (1 - ty) + (b01 * (1 - tx) + b11 * tx) * ty,
        );

        final double lum = r * 0.299 + g * 0.587 + b * 0.114;
        final int chroma = math.max(r, math.max(g, b)) - math.min(r, math.min(g, b));
        final double diff = (localPaperLum - lum) + chroma * 0.35;

        final bool hasPreAlphaInk = hasAlphaBackground && a >= 95 && (lum < 215 || chroma >= 20);
        final bool isBg = !hasPreAlphaInk && (diff < 26.0 || (lum > 228 && chroma < 22));
        if (isBg) continue;

        int outAlpha;
        if (diff >= 52.0) {
          outAlpha = a;
        } else {
          final double strength = ((diff - 26.0) / 26.0).clamp(0.0, 1.0);
          outAlpha = math.min(a, (255 * strength).round().clamp(24, 255));
        }

        mask[pxIdx] = 1;
        out[off] = r;
        out[off + 1] = g;
        out[off + 2] = b;
        out[off + 3] = outAlpha;
      }
    }

    // Strip dark gallery letterbox bars & thin edge screenshot borders (top/bottom first, then left/right)
    final List<int> rowCounts = List.filled(h, 0);
    for (int y = 0; y < h; y++) {
      int rc = 0;
      final int base = y * w;
      for (int x = 0; x < w; x++) {
        if (mask[base + x] == 1) {
          rc++;
        }
      }
      rowCounts[y] = rc;
    }

    final int rowBarThresh = (w * 0.45).ceil();
    int topY = 0;
    while (topY < h && rowCounts[topY] >= rowBarThresh) {
      final int base = topY * w;
      for (int x = 0; x < w; x++) {
        mask[base + x] = 0;
      }
      topY++;
    }
    int bottomY = h - 1;
    while (bottomY >= topY && rowCounts[bottomY] >= rowBarThresh) {
      final int base = bottomY * w;
      for (int x = 0; x < w; x++) {
        mask[base + x] = 0;
      }
      bottomY--;
    }

    final int remainingH = math.max(1, bottomY - topY + 1);
    final List<int> colCounts = List.filled(w, 0);
    for (int y = topY; y <= bottomY; y++) {
      final int base = y * w;
      for (int x = 0; x < w; x++) {
        if (mask[base + x] == 1) {
          colCounts[x]++;
        }
      }
    }
    final int colBarThresh = (remainingH * 0.45).ceil();
    for (int x = 0; x < w && colCounts[x] >= colBarThresh; x++) {
      for (int y = 0; y < h; y++) {
        mask[y * w + x] = 0;
      }
    }
    for (int x = w - 1; x >= 0 && colCounts[x] >= colBarThresh; x--) {
      for (int y = 0; y < h; y++) {
        mask[y * w + x] = 0;
      }
    }

    // Remove large dark regions connected to the outer 3px frame via BFS
    final Uint8List visited = Uint8List(totalPixels);
    final int minAreaToStrip = math.max(250, (totalPixels * 0.006).floor());
    final List<int> queue = [];
    for (int y = 0; y < h; y++) {
      for (int x = 0; x < w; x++) {
        if (x >= 3 && x < w - 3 && y >= 3 && y < h - 3) continue;
        final int startIdx = y * w + x;
        if (mask[startIdx] != 1 || visited[startIdx] == 1) continue;

        queue.clear();
        queue.add(startIdx);
        visited[startIdx] = 1;
        int cMinX = w, cMaxX = 0, cMinY = h, cMaxY = 0;

        for (int qi = 0; qi < queue.length; qi++) {
          final int cur = queue[qi];
          final int cx = cur % w;
          final int cy = cur ~/ w;
          if (cx < cMinX) cMinX = cx;
          if (cx > cMaxX) cMaxX = cx;
          if (cy < cMinY) cMinY = cy;
          if (cy > cMaxY) cMaxY = cy;

          if (cx > 0) {
            final int nb = cur - 1;
            if (mask[nb] == 1 && visited[nb] == 0) {
              visited[nb] = 1;
              queue.add(nb);
            }
          }
          if (cx + 1 < w) {
            final int nb = cur + 1;
            if (mask[nb] == 1 && visited[nb] == 0) {
              visited[nb] = 1;
              queue.add(nb);
            }
          }
          if (cy > 0) {
            final int nb = cur - w;
            if (mask[nb] == 1 && visited[nb] == 0) {
              visited[nb] = 1;
              queue.add(nb);
            }
          }
          if (cy + 1 < h) {
            final int nb = cur + w;
            if (mask[nb] == 1 && visited[nb] == 0) {
              visited[nb] = 1;
              queue.add(nb);
            }
          }
        }

        final int cW = cMaxX - cMinX + 1;
        final int cH = cMaxY - cMinY + 1;
        final int compCount = queue.length;
        final bool isBorderFrame = compCount >= minAreaToStrip ||
            (cW >= w * 0.35 && cH <= 18) ||
            (cH >= h * 0.35 && cW <= 18);
        if (isBorderFrame) {
          for (final int cIdx in queue) {
            mask[cIdx] = 0;
          }
        }
      }
    }

    // Despeckle tiny isolated dust dots (< 12 px) before canonical scaling
    final Uint8List despeckleVisited = Uint8List(totalPixels);
    final List<int> dQueue = [];
    for (int y = 0; y < h; y++) {
      final int base = y * w;
      for (int x = 0; x < w; x++) {
        final int sIdx = base + x;
        if (mask[sIdx] != 1 || despeckleVisited[sIdx] == 1) continue;
        dQueue.clear();
        dQueue.add(sIdx);
        despeckleVisited[sIdx] = 1;
        for (int qi = 0; qi < dQueue.length; qi++) {
          final int cur = dQueue[qi];
          final int cx = cur % w;
          final int cy = cur ~/ w;
          for (int dy = -1; dy <= 1; dy++) {
            final int ny = cy + dy;
            if (ny < 0 || ny >= h) continue;
            for (int dx = -1; dx <= 1; dx++) {
              if (dx == 0 && dy == 0) continue;
              final int nx = cx + dx;
              if (nx < 0 || nx >= w) continue;
              final int nb = ny * w + nx;
              if (mask[nb] == 1 && despeckleVisited[nb] == 0) {
                despeckleVisited[nb] = 1;
                dQueue.add(nb);
              }
            }
          }
          if (dQueue.length >= 12) break;
        }
        if (dQueue.length < 12) {
          for (final int dIdx in dQueue) {
            mask[dIdx] = 0;
          }
        }
      }
    }

    int minX = w, minY = h, maxX = -1, maxY = -1;
    int inkPixels = 0, strongInkPixels = 0;
    for (int y = 0; y < h; y++) {
      final int base = y * w;
      for (int x = 0; x < w; x++) {
        final int pxIdx = base + x;
        final int off = pxIdx * 4;
        if (mask[pxIdx] != 1) {
          out[off] = 0;
          out[off + 1] = 0;
          out[off + 2] = 0;
          out[off + 3] = 0;
          continue;
        }
        inkPixels++;
        if (out[off + 3] >= 100) {
          strongInkPixels++;
          if (x < minX) minX = x;
          if (x > maxX) maxX = x;
          if (y < minY) minY = y;
          if (y > maxY) maxY = y;
        }
      }
    }

    final double inkRatio = inkPixels / math.max(1, totalPixels);
    if (strongInkPixels < 25 || maxX <= minX || maxY <= minY || (maxX - minX) < 8 || (maxY - minY) < 4) {
      throw Exception('Could not detect a clear handwritten signature. Please sign clearly on plain white paper and upload a well-lit photo.');
    }
    if (inkRatio > 0.65) {
      throw Exception('The uploaded image has too much dark background or noise. Please upload a photo of your signature on plain white paper.');
    }

    // High-Resolution Smooth Vector-Like Beautification (NO binary skeletonization -> zero dots/lumps):
    // 1) Normalize cropped continuous-tone opacity onto HD 1150x380 canonical canvas
    // 2) Measure natural stroke thickness & apply continuous soft-max / soft-min to constant ~11px stroke
    // 3) Apply 3x3 Gaussian anti-aliasing + Hermite smoothstep in Crimson Red (#C62828)
    final int sigW = maxX - minX + 1;
    final int sigH = maxY - minY + 1;

    final Uint8List srcCropRgba = Uint8List(sigW * sigH * 4);
    for (int cy = 0; cy < sigH; cy++) {
      final int srcBase = ((minY + cy) * w + minX) * 4;
      final int dstBase = cy * sigW * 4;
      for (int cx = 0; cx < sigW; cx++) {
        final int rawA = out[srcBase + cx * 4 + 3];
        if (rawA == 0) continue;
        final double rawOp = rawA / 255.0;
        final double boost = math.min(1.0, math.pow(rawOp, 0.55).toDouble() * 1.25);
        srcCropRgba[dstBase + cx * 4 + 3] = (255 * boost).round().clamp(1, 255);
      }
    }

    final Completer<ui.Image> cropCompleter = Completer<ui.Image>();
    ui.decodeImageFromPixels(
      srcCropRgba,
      sigW,
      sigH,
      ui.PixelFormat.rgba8888,
      cropCompleter.complete,
    );
    final ui.Image srcCropImg = await cropCompleter.future;

    final double scale = math.min(1150.0 / sigW, 380.0 / sigH);
    final int innerW = math.max(24, (sigW * scale).round());
    final int innerH = math.max(16, (sigH * scale).round());
    const int cPad = 18;
    final int cW = innerW + 2 * cPad;
    final int cH = innerH + 2 * cPad;

    final ui.PictureRecorder recorder = ui.PictureRecorder();
    final ui.Canvas canvas = ui.Canvas(recorder);
    canvas.drawImageRect(
      srcCropImg,
      ui.Rect.fromLTWH(0, 0, sigW.toDouble(), sigH.toDouble()),
      ui.Rect.fromLTWH(cPad.toDouble(), cPad.toDouble(), innerW.toDouble(), innerH.toDouble()),
      ui.Paint()..filterQuality = ui.FilterQuality.high,
    );
    final ui.Picture pic = recorder.endRecording();
    final ui.Image canonImg = await pic.toImage(cW, cH);
    final ByteData? canonData = await canonImg.toByteData(format: ui.ImageByteFormat.rawRgba);
    if (canonData == null) {
      throw Exception('Failed to normalize signature canvas.');
    }
    final Uint8List canonRgba = canonData.buffer.asUint8List();

    final int cTotal = cW * cH;
    Float32List op = Float32List(cTotal);
    for (int i = 0; i < cTotal; i++) {
      op[i] = canonRgba[i * 4 + 3] / 255.0;
    }

    int inkArea = 0;
    int edgeCount = 0;
    for (int y = 1; y < cH - 1; y++) {
      final int base = y * cW;
      for (int x = 1; x < cW - 1; x++) {
        final int idx = base + x;
        if (op[idx] < 0.40) continue;
        inkArea++;
        if (op[idx - 1] < 0.40 || op[idx + 1] < 0.40 || op[idx - cW] < 0.40 || op[idx + cW] < 0.40) {
          edgeCount++;
        }
      }
    }
    final double avgStrokePx = edgeCount > 0 ? (inkArea / edgeCount) * 2.0 : 11.0;
    const double targetStrokePx = 11.0;
    final double deltaR = ((targetStrokePx - avgStrokePx) / 2.0).clamp(-1.5, 4.2);

    if (deltaR > 0.25) {
      final int rInt = (deltaR + 0.9).ceil();
      final List<int> kDx = [];
      final List<int> kDy = [];
      final List<double> kWeight = [];
      for (int dy = -rInt; dy <= rInt; dy++) {
        for (int dx = -rInt; dx <= rInt; dx++) {
          if (dx == 0 && dy == 0) continue;
          final double d = math.sqrt((dx * dx + dy * dy).toDouble());
          final double wFactor = (deltaR + 0.85 - d) / 1.15;
          if (wFactor > 0.0) {
            kDx.add(dx);
            kDy.add(dy);
            kWeight.add(math.min(1.0, wFactor));
          }
        }
      }
      final Float32List dilated = Float32List.fromList(op);
      for (int y = 0; y < cH; y++) {
        final int base = y * cW;
        for (int x = 0; x < cW; x++) {
          final int idx = base + x;
          double best = op[idx];
          if (best < 0.99) {
            for (int ki = 0; ki < kDx.length; ki++) {
              final int nx = x + kDx[ki];
              final int ny = y + kDy[ki];
              if (nx < 0 || nx >= cW || ny < 0 || ny >= cH) continue;
              final double cand = op[ny * cW + nx] * kWeight[ki];
              if (cand > best) {
                best = cand;
                if (best >= 0.99) break;
              }
            }
          }
          dilated[idx] = best;
        }
      }
      op = dilated;
    } else if (deltaR < -0.35) {
      final double erodeR = deltaR.abs();
      final int rInt = (erodeR + 0.3).ceil();
      final List<int> kDx = [];
      final List<int> kDy = [];
      for (int dy = -rInt; dy <= rInt; dy++) {
        for (int dx = -rInt; dx <= rInt; dx++) {
          if (dx == 0 && dy == 0) continue;
          if (math.sqrt((dx * dx + dy * dy).toDouble()) <= erodeR + 0.35) {
            kDx.add(dx);
            kDy.add(dy);
          }
        }
      }
      final Float32List eroded = Float32List.fromList(op);
      for (int y = 0; y < cH; y++) {
        final int base = y * cW;
        for (int x = 0; x < cW; x++) {
          final int idx = base + x;
          double minV = op[idx];
          if (minV > 0.01) {
            for (int ki = 0; ki < kDx.length; ki++) {
              final int nx = x + kDx[ki];
              final int ny = y + kDy[ki];
              final double nv = (nx < 0 || nx >= cW || ny < 0 || ny >= cH) ? 0.0 : op[ny * cW + nx];
              if (nv < minV) {
                minV = nv;
                if (minV <= 0.01) break;
              }
            }
          }
          eroded[idx] = minV;
        }
      }
      op = eroded;
    }

    final Uint8List styledOut = Uint8List(cTotal * 4);
    int finalMinX = cW, finalMinY = cH, finalMaxX = -1, finalMaxY = -1;

    for (int y = 1; y < cH - 1; y++) {
      final int base = y * cW;
      for (int x = 1; x < cW - 1; x++) {
        final int idx = base + x;
        final double blur = (
            4.0 * op[idx] +
            2.0 * (op[idx - 1] + op[idx + 1] + op[idx - cW] + op[idx + cW]) +
            (op[idx - cW - 1] + op[idx - cW + 1] + op[idx + cW - 1] + op[idx + cW + 1])
        ) / 16.0;
        if (blur <= 0.08) continue;
        final double t = ((blur - 0.14) / 0.56).clamp(0.0, 1.0);
        final double finalOp = t * t * (3.0 - 2.0 * t);
        if (finalOp <= 0.04) continue;
        final int alphaByte = (255 * finalOp).round().clamp(1, 255);
        final int off = idx * 4;
        styledOut[off] = 198; // #C62828 R
        styledOut[off + 1] = 40; // G
        styledOut[off + 2] = 40; // B
        styledOut[off + 3] = alphaByte;
        if (alphaByte >= 85) {
          if (x < finalMinX) finalMinX = x;
          if (x > finalMaxX) finalMaxX = x;
          if (y < finalMinY) finalMinY = y;
          if (y > finalMaxY) finalMaxY = y;
        }
      }
    }

    if (finalMaxX <= finalMinX || finalMaxY <= finalMinY) {
      throw Exception('Could not detect a clear handwritten signature. Please sign clearly on plain white paper and upload a well-lit photo.');
    }

    const int pad = 10;
    final int cropX0 = math.max(0, finalMinX - pad);
    final int cropY0 = math.max(0, finalMinY - pad);
    final int cropX1 = math.min(cW - 1, finalMaxX + pad);
    final int cropY1 = math.min(cH - 1, finalMaxY + pad);
    final int cropW = math.max(1, cropX1 - cropX0 + 1);
    final int cropH = math.max(1, cropY1 - cropY0 + 1);

    final Uint8List cropped = Uint8List(cropW * cropH * 4);
    for (int cy = 0; cy < cropH; cy++) {
      final int srcRowStart = ((cropY0 + cy) * cW + cropX0) * 4;
      final int dstRowStart = cy * cropW * 4;
      cropped.setRange(dstRowStart, dstRowStart + cropW * 4, styledOut, srcRowStart);
    }

    final completer = Completer<ui.Image>();
    ui.decodeImageFromPixels(
      cropped,
      cropW,
      cropH,
      ui.PixelFormat.rgba8888,
      completer.complete,
    );
    final ui.Image finalImg = await completer.future;
    final ByteData? pngData = await finalImg.toByteData(format: ui.ImageByteFormat.png);
    if (pngData == null) {
      throw Exception('Failed to encode extracted transparent PNG.');
    }
    final pngBytes = pngData.buffer.asUint8List();

    return {
      'preview_data_url': 'data:image/png;base64,${base64Encode(pngBytes)}',
      'width': cropW,
      'height': cropH,
    };
  }

  Future<Map<String, dynamic>> saveSignature({required String approvedDataUrl}) async {
    final uri = Uri.parse('$_cleanBaseUrl/api/auth/signature');
    final response = await http.post(
      uri,
      headers: _authHeaders,
      body: json.encode({'signature_data_url': approvedDataUrl}),
    );
    final decoded = http.decodeJson(response, fallbackError: 'Failed to save signature');
    if (response.statusCode >= 200 && response.statusCode < 300) {
      final data = decoded['data'];
      if (data is Map) {
        return Map<String, dynamic>.from(data);
      }
      return {};
    }
    throw Exception(http.extractErrorMessage(response, fallback: 'Failed to save signature'));
  }

  Future<Map<String, dynamic>> removeSignature() async {
    final uri = Uri.parse('$_cleanBaseUrl/api/auth/signature');
    final response = await http.delete(uri, headers: _authHeaders);
    final decoded = http.decodeJson(response, fallbackError: 'Failed to remove signature');
    if (response.statusCode >= 200 && response.statusCode < 300) {
      final data = decoded['data'];
      if (data is Map) {
        return Map<String, dynamic>.from(data);
      }
      return {};
    }
    throw Exception(http.extractErrorMessage(response, fallback: 'Failed to remove signature'));
  }

  /// Decode `data:image/...;base64,...` strings safely to raw bytes.
  static Uint8List? decodeDataUrl(String? dataUrl) {
    if (dataUrl == null || dataUrl.trim().isEmpty) return null;
    try {
      final trimmed = dataUrl.trim();
      final idx = trimmed.indexOf(',');
      final b64 = idx >= 0 ? trimmed.substring(idx + 1) : trimmed;
      final bytes = base64Decode(b64);
      return bytes.isEmpty ? null : bytes;
    } catch (_) {
      return null;
    }
  }

  /// Resolve a relative or remote media URL into bytes, falling back to `/api/common/media`
  /// when S3 buckets deny unauthenticated direct reads.
  static Future<Uint8List?> fetchImageBytes({
    required String baseUrl,
    required String token,
    required String? rawUrl,
  }) async {
    if (rawUrl == null || rawUrl.trim().isEmpty) return null;
    final cleanUrl = rawUrl.trim();
    if (cleanUrl.startsWith('data:')) {
      return decodeDataUrl(cleanUrl);
    }

    final cleanBase = baseUrl.replaceAll(RegExp(r'/+$'), '');
    final String resolved = cleanUrl.startsWith('http://') || cleanUrl.startsWith('https://')
        ? cleanUrl
        : '$cleanBase/${cleanUrl.replaceFirst(RegExp(r'^/+'), '')}';

    try {
      final directResp = await http.getRaw(
        Uri.parse(resolved),
        timeout: const Duration(seconds: 6),
      );
      if (directResp.statusCode == 200 && directResp.bodyBytes.isNotEmpty) {
        return directResp.bodyBytes;
      }
    } catch (_) {
      // Fallback to authenticated common/media proxy below
    }

    if (cleanBase.isEmpty || token.isEmpty) return null;
    try {
      final proxyUri = Uri.parse('$cleanBase/api/common/media').replace(
        queryParameters: {'url': cleanUrl},
      );
      final proxyResp = await http.getRaw(
        proxyUri,
        headers: {'Authorization': 'Bearer $token'},
        timeout: const Duration(seconds: 8),
      );
      if (proxyResp.statusCode == 200 && proxyResp.bodyBytes.isNotEmpty) {
        return proxyResp.bodyBytes;
      }
    } catch (_) {}

    return null;
  }
}
