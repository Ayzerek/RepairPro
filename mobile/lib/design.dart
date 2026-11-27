import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import 'request.dart';

const ink = Color(0xFF0F172A);
const primaryBlue = Color(0xFF1959D3);
const teal = primaryBlue;
const mint = Color(0xFFDBEAFE);
const muted = Color(0xFF475569);
const paper = Color(0xFFF8FAFC);
const edge = Color(0xFFE2E8F0);
const headerGradient = LinearGradient(
  begin: Alignment.topLeft,
  end: Alignment.bottomRight,
  colors: [Color(0xFF0F172A), Color(0xFF1E293B)],
);
const panel = BoxDecoration(
  color: Colors.white,
  borderRadius: BorderRadius.all(Radius.circular(18)),
  border: Border.fromBorderSide(BorderSide(color: edge)),
  boxShadow: [
    BoxShadow(color: Color(0x090F172A), blurRadius: 18, offset: Offset(0, 5))
  ],
);
const headline = TextStyle(
    fontSize: 29,
    height: 1.14,
    fontWeight: FontWeight.w800,
    letterSpacing: -.9,
    color: ink);
const sectionTitle = TextStyle(
    fontSize: 18, fontWeight: FontWeight.w700, letterSpacing: -.35, color: ink);
const meta = TextStyle(fontSize: 13, color: muted, height: 1.4);

ThemeData repairTheme() => ThemeData(
      useMaterial3: true,
      scaffoldBackgroundColor: paper,
      colorScheme: ColorScheme.fromSeed(seedColor: primaryBlue).copyWith(
        primary: primaryBlue,
        onPrimary: Colors.white,
        surface: Colors.white,
        onSurface: ink,
        outline: edge,
      ),
      appBarTheme: const AppBarTheme(
        backgroundColor: ink,
        foregroundColor: Colors.white,
        systemOverlayStyle: SystemUiOverlayStyle.light,
        surfaceTintColor: Colors.transparent,
      ),
      filledButtonTheme: FilledButtonThemeData(
        style: FilledButton.styleFrom(
          minimumSize: const Size(0, 48),
          textStyle: const TextStyle(fontWeight: FontWeight.w700, fontSize: 15),
          shape:
              RoundedRectangleBorder(borderRadius: BorderRadius.circular(12)),
        ),
      ),
      outlinedButtonTheme: OutlinedButtonThemeData(
          style: OutlinedButton.styleFrom(
        minimumSize: const Size(0, 48),
        side: const BorderSide(color: Color(0xFFCBD5E1)),
        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12)),
      )),
      inputDecorationTheme: InputDecorationTheme(
        filled: true,
        fillColor: Colors.white,
        border: OutlineInputBorder(borderRadius: BorderRadius.circular(12)),
        enabledBorder: OutlineInputBorder(
            borderRadius: BorderRadius.circular(12),
            borderSide: const BorderSide(color: Color(0xFFCBD5E1))),
      ),
      navigationBarTheme: const NavigationBarThemeData(
        backgroundColor: Colors.white,
        indicatorColor: Color(0xFFDBEAFE),
        height: 68,
        surfaceTintColor: Colors.transparent,
        iconTheme: WidgetStateProperty.fromMap({
          WidgetState.selected: IconThemeData(color: Color(0xFF1D4ED8)),
          WidgetState.any: IconThemeData(color: muted),
        }),
        labelTextStyle: WidgetStateProperty.fromMap({
          WidgetState.selected: TextStyle(
              color: Color(0xFF1D4ED8),
              fontSize: 12,
              fontWeight: FontWeight.w700),
          WidgetState.any: TextStyle(
              color: muted, fontSize: 12, fontWeight: FontWeight.w500),
        }),
      ),
    );

class PageBody extends StatelessWidget {
  const PageBody({super.key, required this.children});
  final List<Widget> children;
  @override
  Widget build(BuildContext context) => SafeArea(
        top: false,
        child: Align(
          alignment: Alignment.topCenter,
          child: ConstrainedBox(
            constraints: const BoxConstraints(maxWidth: 620),
            child: ListView(
              padding: const EdgeInsets.fromLTRB(16, 18, 16, 28),
              children: children,
            ),
          ),
        ),
      );
}

class Mark extends StatelessWidget {
  const Mark({super.key, this.large = false});
  final bool large;
  @override
  Widget build(BuildContext context) {
    final size = large ? 54.0 : 34.0;
    return Container(
      width: size,
      height: size,
      decoration: BoxDecoration(
        color: large ? const Color(0xFFE0ECFF) : const Color(0xFF203653),
        borderRadius: BorderRadius.circular(large ? 16 : 10),
      ),
      child: Stack(alignment: Alignment.center, children: [
        Icon(Icons.laptop_mac_rounded,
            size: size * .74,
            color: large ? primaryBlue : const Color(0xFF78ABFF)),
        Transform.translate(
          offset: Offset(0, -size * .045),
          child: Icon(Icons.add_rounded,
              size: size * .31,
              color: large ? primaryBlue : const Color(0xFF78ABFF)),
        ),
      ]),
    );
  }
}

IconData deviceIcon(String name) {
  final s = name.toLowerCase();
  if (s.contains('canon') || s.contains('принтер') || s.contains('epson'))
    return Icons.print_outlined;
  if (s.contains('galaxy') || s.contains('iphone') || s.contains('телефон'))
    return Icons.smartphone_outlined;
  return Icons.devices_outlined;
}

class StatusLabel extends StatelessWidget {
  const StatusLabel(this.item, {super.key});
  final RepairRequest item;
  @override
  Widget build(BuildContext context) {
    final (bg, fg) = item.editable
        ? (const Color(0xFFE1ECFC), const Color(0xFF28589A))
        : item.complete
            ? (const Color(0xFFDBF3E1), const Color(0xFF21613F))
            : (const Color(0xFFFFECCA), const Color(0xFF80520A));
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 9, vertical: 4),
      decoration: BoxDecoration(
        color: bg,
        borderRadius: BorderRadius.circular(20),
      ),
      child: Text(
        item.displayStatus,
        style: TextStyle(fontSize: 12, color: fg, fontWeight: FontWeight.w700),
      ),
    );
  }
}

class RequestCard extends StatelessWidget {
  const RequestCard(this.item, this.open, {super.key});
  final RepairRequest item;
  final VoidCallback open;
  @override
  Widget build(BuildContext context) => Padding(
        padding: const EdgeInsets.only(bottom: 10),
        child: Material(
          color: Colors.white,
          elevation: 1,
          shadowColor: const Color(0x180F172A),
          shape: RoundedRectangleBorder(
            borderRadius: BorderRadius.circular(16),
            side: const BorderSide(color: edge),
          ),
          child: InkWell(
            borderRadius: BorderRadius.circular(16),
            onTap: open,
            child: Padding(
              padding: const EdgeInsets.all(15),
              child: Row(
                children: [
                  Container(
                    width: 43,
                    height: 46,
                    decoration: BoxDecoration(
                      color: const Color(0xFFEFF6FF),
                      borderRadius: BorderRadius.circular(11),
                    ),
                    child: Icon(deviceIcon(item.device), color: teal),
                  ),
                  const SizedBox(width: 13),
                  Expanded(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Text(
                          item.number,
                          style: meta.copyWith(
                              fontSize: 11,
                              letterSpacing: .7,
                              fontWeight: FontWeight.w600),
                        ),
                        const SizedBox(height: 2),
                        Text(
                          item.device,
                          style: const TextStyle(
                            color: ink,
                            fontWeight: FontWeight.w700,
                            fontSize: 16,
                          ),
                        ),
                        const SizedBox(height: 7),
                        StatusLabel(item),
                      ],
                    ),
                  ),
                  const Icon(Icons.chevron_right, size: 20, color: muted),
                ],
              ),
            ),
          ),
        ),
      );
}

class EmptyList extends StatelessWidget {
  const EmptyList(this.message, {super.key});
  final String message;
  @override
  Widget build(BuildContext context) => Container(
        padding: const EdgeInsets.all(24),
        decoration: panel,
        child: Text(message, style: meta, textAlign: TextAlign.center),
      );
}

void feedback(BuildContext context, String message) {
  final m = ScaffoldMessenger.of(context);
  m.hideCurrentSnackBar();
  m.showSnackBar(SnackBar(content: Text(message)));
}
