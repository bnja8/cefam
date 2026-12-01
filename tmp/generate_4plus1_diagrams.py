from pathlib import Path
from math import atan2, cos, sin, pi
from PIL import Image, ImageDraw, ImageFont

ROOT = Path(__file__).resolve().parents[1]
OUT = ROOT / "docs" / "diagramas_4mas1_farmacia_asistencial"
OUT.mkdir(parents=True, exist_ok=True)
REG = r"C:\Windows\Fonts\segoeui.ttf"
SEMI = r"C:\Windows\Fonts\seguisb.ttf"
BOLD = r"C:\Windows\Fonts\segoeuib.ttf"
NAVY, INK, MUTED, BG, WHITE = "#123D4D", "#183846", "#59717B", "#F4F8FA", "#FFFFFF"
RED, LOGIC, DEPLOY, PROCESS, PHYSICAL, SCENARIO = "#D9342B", "#1485B5", "#E75757", "#27A85F", "#7650C8", "#EB9B32"
PALE_BLUE, PALE_RED, PALE_GREEN, PALE_PURPLE, PALE_ORANGE = "#E6F3F8", "#FCECEC", "#E9F7EF", "#F0ECFA", "#FFF3E1"

def font(size, weight="regular"):
    return ImageFont.truetype({"regular": REG, "semi": SEMI, "bold": BOLD}[weight], size)

def base(title, view, subtitle, accent, width=2200, height=1320):
    im = Image.new("RGB", (width, height), BG)
    d = ImageDraw.Draw(im)
    d.rectangle((0, 0, width, 152), fill=NAVY)
    d.rectangle((0, 0, 16, 152), fill=accent)
    d.text((58, 24), view.upper(), font=font(23, "bold"), fill="#B8D6E0")
    d.text((58, 54), title, font=font(40, "bold"), fill=WHITE)
    d.text((60, 111), subtitle, font=font(20), fill="#D4E4E9")
    d.line((55, height - 60, width - 55, height - 60), fill="#D4E0E4", width=2)
    d.text((58, height - 45), "Proyecto Integrado · Farmacia Asistencial CESFAM", font=font(16), fill=MUTED)
    d.text((width - 58, height - 45), "Basado en la estructura y permisos del proyecto", font=font(15), fill=MUTED, anchor="ra")
    return im, d

def wrapped(d, text, x, y, width, fnt, fill=INK, spacing=6, centered=False):
    lines = []
    for para in str(text).split("\n"):
        words, line = para.split(), ""
        for word in words:
            candidate = word if not line else line + " " + word
            if d.textbbox((0, 0), candidate, font=fnt)[2] <= width or not line:
                line = candidate
            else:
                lines.append(line)
                line = word
        if line:
            lines.append(line)
    for line in lines:
        if centered:
            d.text((x + width / 2, y), line, font=fnt, fill=fill, anchor="ma")
        else:
            d.text((x, y), line, font=fnt, fill=fill)
        y += fnt.size + spacing
    return y

def rounded(d, rect, fill=WHITE, outline="#BCD0D8", radius=20, width=3):
    d.rounded_rectangle(rect, radius=radius, fill=fill, outline=outline, width=width)

def head(d, start, end, color, size=16):
    a = atan2(end[1]-start[1], end[0]-start[0])
    p1 = (end[0]-size*cos(a-pi/6), end[1]-size*sin(a-pi/6))
    p2 = (end[0]-size*cos(a+pi/6), end[1]-size*sin(a+pi/6))
    d.polygon([end, p1, p2], fill=color)

def arrow(d, pts, label=None, color="#73909C", width=4, label_xy=None, dashed=False):
    if dashed:
        for a, b in zip(pts, pts[1:]):
            dx, dy = b[0]-a[0], b[1]-a[1]
            length = (dx*dx + dy*dy)**0.5
            if not length: continue
            ux, uy = dx/length, dy/length
            pos = 0
            while pos < length:
                stop = min(pos+11, length)
                d.line((a[0]+ux*pos, a[1]+uy*pos, a[0]+ux*stop, a[1]+uy*stop), fill=color, width=width)
                pos += 20
    else:
        d.line(pts, fill=color, width=width, joint="curve")
    if len(pts) > 1: head(d, pts[-2], pts[-1], color)
    if label and label_xy:
        f = font(16, "semi")
        b = d.textbbox(label_xy, label, font=f)
        d.rounded_rectangle((b[0]-8,b[1]-4,b[2]+8,b[3]+4), radius=7, fill=WHITE)
        d.text(label_xy, label, font=f, fill=color)

def card(d, rect, title, body, accent, fill=WHITE, title_size=25, body_size=20):
    x1,y1,x2,y2=rect
    rounded(d, rect, fill=fill, outline=accent, radius=19, width=3)
    d.rounded_rectangle((x1,y1,x2,y1+57), radius=19, fill=accent)
    d.rectangle((x1,y1+34,x2,y1+57), fill=accent)
    d.text((x1+18,y1+12),title,font=font(title_size,"bold"),fill=WHITE)
    y=y1+74
    for item in body:
        prefix = "• " if not item.startswith(("«","→","↳")) else ""
        y=wrapped(d,prefix+item,x1+18,y,x2-x1-36,font(body_size),fill=INK,spacing=4)+5

def entity(d,x,y,w,h,name,fields,accent):
    rounded(d,(x,y,x+w,y+h),fill=WHITE,outline=accent,radius=14,width=3)
    d.rectangle((x+2,y+2,x+w-2,y+50),fill=accent)
    d.text((x+14,y+10),name,font=font(22,"bold"),fill=WHITE)
    yy=y+62
    for field in fields: yy=wrapped(d,field,x+14,yy,w-28,font(17),fill=INK,spacing=3)+1

def uml_class(d, rect, name, stereotype, attributes, operations, accent):
    """Dibuja los tres compartimentos UML de una clase o registro persistido."""
    x1,y1,x2,y2=rect
    d.rectangle(rect,fill=WHITE,outline=accent,width=3)
    header=64
    d.rectangle((x1+2,y1+2,x2-2,y1+header),fill=accent)
    title=(f"«{stereotype}»  {name}" if stereotype else name)
    d.text(((x1+x2)//2,y1+header//2),title,font=font(20,"bold"),fill=WHITE,anchor="mm")
    attr_end=y1+header+104
    d.line((x1,attr_end,x2,attr_end),fill=accent,width=2)
    ops_end=y2-2
    d.line((x1,ops_end,x2,ops_end),fill=accent,width=2)
    yy=y1+header+10
    for item in attributes:
        yy=wrapped(d,item,x1+14,yy,x2-x1-28,font(16),fill=INK,spacing=2)+2
    yy=attr_end+10
    for item in operations:
        wrapped(d,item,x1+14,yy,x2-x1-28,font(15,"semi"),fill=LOGIC,spacing=2)
        yy += 23

def component_box(d, rect, title, subtitle, accent):
    """Representa un componente UML con puertos laterales y símbolo de componente."""
    x1,y1,x2,y2=rect
    d.rectangle(rect,fill=PALE_BLUE,outline=accent,width=4)
    d.rectangle((x1+2,y1+2,x2-2,y1+48),fill=accent)
    d.text(((x1+x2)//2,y1+24),title,font=font(21,"bold"),fill=WHITE,anchor="mm")
    wrapped(d,subtitle,x1+18,y1+66,x2-x1-36,font(17),fill=INK,spacing=4,centered=True)
    # Los cuadrados representan puntos de conexión del componente.
    for py in (y1+58,y2-42):
        d.rectangle((x1-12,py,x1+12,py+24),fill=WHITE,outline=accent,width=3)
    # El pequeño glifo de la esquina indica que el elemento es un componente UML.
    gx,gy=x2-27,y1+12
    d.rectangle((gx,gy,gx+14,gy+9),outline=WHITE,width=2)
    d.rectangle((gx-5,gy+4,gx+19,gy+13),outline=WHITE,width=2)

def package(d,x,y,w,h,name,items,accent,fill,item_size=19):
    d.rounded_rectangle((x,y,x+w,y+h),radius=14,fill=fill,outline=accent,width=3)
    d.rounded_rectangle((x+14,y-27,x+min(int(w*.65),350),y+17),radius=9,fill=accent,outline=accent,width=2)
    d.rectangle((x+15,y+4,x+min(int(w*.65)-1,349),y+17),fill=accent)
    d.text((x+28,y-23),name,font=font(20,"bold"),fill=WHITE)
    yy=y+35
    for item in items: yy=wrapped(d,item,x+22,yy,w-44,font(item_size),fill=INK,spacing=5)+6

def stick_actor(d,x,y,label,accent):
    d.ellipse((x-28,y-120,x+28,y-64),fill=WHITE,outline=accent,width=4)
    d.line((x,y-64,x,y+34),fill=accent,width=5)
    d.line((x-53,y-22,x+53,y-22),fill=accent,width=5)
    d.line((x,y+34,x-46,y+104),fill=accent,width=5)
    d.line((x,y+34,x+46,y+104),fill=accent,width=5)
    wrapped(d,label,x-120,y+118,240,font(21,"bold"),fill=INK,centered=True)

def save(im, rel):
    path=OUT/rel
    path.parent.mkdir(parents=True,exist_ok=True)
    im.save(path,optimize=True)

def overview():
    im,d=base("Arquitectura 4+1 del proyecto","Mapa de vistas","Cada vista se entrega también como PNG individual.",NAVY,2000,1320)
    arrow(d,[(840,540),(970,590)],color="#95AAB2",width=3)
    arrow(d,[(1160,540),(1030,590)],color="#95AAB2",width=3)
    arrow(d,[(840,735),(970,685)],color="#95AAB2",width=3)
    arrow(d,[(1160,735),(1030,685)],color="#95AAB2",width=3)
    card(d,(70,190,875,540),"VISTA LÓGICA",["Usuario final · estructura y funcionalidades","Diagrama de clases","Diagrama de comunicación","Diagrama de secuencia"],LOGIC,PALE_BLUE,29,22)
    card(d,(1125,190,1930,540),"VISTA DE DESPLIEGUE",["Organización funcional del software","Diagrama de componentes","Diagrama de paquetes","Módulos y dependencias"],DEPLOY,PALE_RED,29,22)
    card(d,(70,755,875,1105),"VISTA DE PROCESOS",["Operación diaria · recorrido habitual","Diagrama de actividad"],PROCESS,PALE_GREEN,29,22)
    card(d,(1125,755,1930,1105),"VISTA FÍSICA",["Ingeniería de sistemas · ubicación tecnológica","Topología del sistema","Diagrama de despliegue"],PHYSICAL,PALE_PURPLE,29,22)
    d.ellipse((795,540,1205,745),fill=PALE_ORANGE,outline=SCENARIO,width=5)
    d.text((1000,568),"+1",font=font(34,"bold"),fill=INK,anchor="mm")
    d.text((1000,613),"VISTA DE ESCENARIOS",font=font(23,"bold"),fill=INK,anchor="mm")
    d.text((1000,653),"Casos de uso por perfil",font=font(19),fill=MUTED,anchor="mm")
    d.text((1000,685),"Gerencia · Admin. sede · QF · Técnico",font=font(16,"semi"),fill=INK,anchor="mm")
    save(im,"00_mapa_4mas1.png")

def classes():
    im,d=base("Diagrama de clases del dominio","Vista lógica · 1 de 3","Clases Eloquent y registros persistidos relacionados con recetas, entregas e inventario.",LOGIC,2200,1510)
    x=[65,605,1145,1685]; y=[230,565,900]; w,h=450,250
    # Fila 1: identidad, sede y ficha clínica.
    uml_class(d,(x[0],y[0],x[0]+w,y[0]+h),"Usuario","Model",["- usuario_id", "- rut · activo · sede_id"],["+ roles()", "+ personalSalud()", "+ sede() · + hasPermission()"],LOGIC)
    uml_class(d,(x[1],y[0],x[1]+w,y[0]+h),"Sede","Model",["- sede_id · public_id", "- nombre · región · ciudad"],["+ region()", "+ ciudad() · + edificios()"],LOGIC)
    uml_class(d,(x[2],y[0],x[2]+w,y[0]+h),"PersonalSalud","Model",["- personal_id · usuario_id", "- sede_id · especialidad · activo"],["+ usuario()", "+ sede()"],LOGIC)
    uml_class(d,(x[3],y[0],x[3]+w,y[0]+h),"Paciente","Model",["- paciente_id · public_id", "- rut · datos personales"],["+ scopeActive()", "+ getNombreCompletoAttribute()"],PROCESS)
    # Fila 2: prescripción y catálogo de productos.
    uml_class(d,(x[0],y[1],x[0]+w,y[1]+h),"Lote","registro DB",["- lote_id · producto_id", "- numero_lote · fecha_vencimiento", "- estado_lote · ubicación"],["—  Tabla consultada por Query Builder"],DEPLOY)
    uml_class(d,(x[1],y[1],x[1]+w,y[1]+h),"Producto","Model",["- producto_id · public_id", "- código · nombre · unidad"],["+ formaFarmaceutica()", "+ principiosActivos() · + unidades()", "+ sede() · + presentaciones()"],DEPLOY)
    uml_class(d,(x[2],y[1],x[2]+w,y[1]+h),"RecetaDetalle","registro DB",["- receta_detalle_id · receta_id", "- producto_id · dosis · cantidad", "- vía · frecuencia · duración"],["—  Tabla consultada por Query Builder"],LOGIC)
    uml_class(d,(x[3],y[1],x[3]+w,y[1]+h),"Receta","registro DB",["- receta_id · paciente_id", "- profesional_id · sede_id", "- tipo · emisión · vencimiento"],["—  Tabla consultada por Query Builder"],LOGIC)
    # Fila 3: existencias y trazabilidad de cada dispensación.
    uml_class(d,(x[0],y[2],x[0]+w,y[2]+h),"Ubicación","registro DB",["- ubicacion_id · sede_id", "- nombre · tipo · activo"],["—  Tabla consultada por Query Builder"],DEPLOY)
    uml_class(d,(x[1],y[2],x[1]+w,y[2]+h),"Inventario","registro DB",["- lote_id · ubicacion_id", "- cantidad · stock mínimo"],["—  Tabla consultada por Query Builder"],DEPLOY)
    uml_class(d,(x[2],y[2],x[2]+w,y[2]+h),"EntregaDetalle","registro DB",["- entrega_id · producto_id", "- lote_id · cantidad entregada"],["—  Tabla consultada por Query Builder"],SCENARIO)
    uml_class(d,(x[3],y[2],x[3]+w,y[2]+h),"Entrega","registro DB",["- entrega_id · paciente_id", "- receta_id opcional · sede_id", "- responsable · fecha"],["—  Tabla consultada por Query Builder"],SCENARIO)
    # Asociaciones del modelo. Los números junto a cada extremo indican multiplicidad.
    for a,b,label in [
        ((x[0]+w,y[0]+125),(x[1],y[0]+125),"*  —  1"),
        ((x[1]+w,y[0]+125),(x[2],y[0]+125),"1  —  *"),
        ((x[0]+w,y[1]+125),(x[1],y[1]+125),"*  —  1"),
        ((x[1]+w,y[1]+125),(x[2],y[1]+125),"1  —  *"),
        ((x[2]+w,y[1]+125),(x[3],y[1]+125),"*  —  1"),
        ((x[0]+w,y[2]+125),(x[1],y[2]+125),"1  —  *"),
        ((x[1]+w,y[2]+125),(x[2],y[2]+125),"lote aplicado"),
        ((x[2]+w,y[2]+125),(x[3],y[2]+125),"*  —  1"),
    ]:
        d.line((a,b),fill="#657F89",width=3)
        d.ellipse((a[0]-5,a[1]-5,a[0]+5,a[1]+5),fill="#657F89")
        d.ellipse((b[0]-5,b[1]-5,b[0]+5,b[1]+5),fill="#657F89")
        mx=(a[0]+b[0])//2
        bounds=d.textbbox((0,0),label,font=font(14,"semi"))
        tw=bounds[2]-bounds[0]
        d.rounded_rectangle((mx-tw//2-5,a[1]-27,mx+tw//2+5,a[1]-5),radius=4,fill=WHITE)
        d.text((mx,a[1]-16),label,font=font(14,"semi"),fill=MUTED,anchor="mm")
    # Relaciones verticales alineadas para mostrar las referencias del registro.
    for col, top_row, low_row, label in [(3,0,1,"1 : 0..*"),(3,1,2,"1 : 0..*"),(0,1,2,"1 : *")]:
        xx=x[col]+w//2
        ya=y[top_row]+h
        yb=y[low_row]
        d.line((xx,ya,xx,yb),fill="#657F89",width=3)
        d.text((xx+10,(ya+yb)//2),label,font=font(14,"semi"),fill=MUTED)
    # El profesional emisor se conecta con Receta por el margen libre entre columnas.
    d.line((x[2]+w,y[0]+125,x[3]-45,y[0]+125,x[3]-45,y[1]+125,x[3],y[1]+125),fill="#657F89",width=3,joint="curve")
    d.text((x[3]-44,(y[0]+h+y[1])//2),"emite",font=font(13,"semi"),fill=MUTED,anchor="mm")
    rounded(d,(65,1245,2135,1370),fill=WHITE,outline="#C8D8DE",radius=15,width=2)
    wrapped(d,"Las clases marcadas «registro DB» corresponden a tablas que la aplicación consulta con Query Builder. Las demás son modelos Eloquent. La ficha del paciente y el catálogo son institucionales; recetas, personal y stock se operan bajo sede.",90,1268,2010,font(17),fill=MUTED,spacing=5)
    save(im,"01_vista_logica/01_diagrama_de_clases.png")

def communication():
    im,d=base("Diagrama de comunicación · dispensación","Vista lógica · 2 de 3","Objetos participantes y mensajes numerados del flujo habitual de una entrega.",LOGIC,2200,1320)
    card(d,(65,510,300,700),"Actor",["Técnico o QF"],SCENARIO,PALE_ORANGE,23,19)
    card(d,(385,510,760,700),"Interfaz web",["Blade + JavaScript","paciente y detalle"],LOGIC,PALE_BLUE,23,19)
    card(d,(790,240,1190,430),"Middleware",["sesión · permiso","contexto firmado","sede operativa"],DEPLOY,PALE_RED,22,18)
    card(d,(1260,240,1660,430),"Controller",["DispensationController","FormRequest"],LOGIC,PALE_BLUE,22,18)
    card(d,(1260,690,1660,880),"StoreAction",["transacción de entrega","validación de receta"],SCENARIO,PALE_ORANGE,22,18)
    card(d,(790,690,1190,880),"FEFO allocator",["lotes elegibles","vencimiento próximo"],DEPLOY,PALE_RED,22,18)
    card(d,(385,950,760,1140),"MySQL",["entrega · detalle","inventario · kardex"],DEPLOY,PALE_RED,22,18)
    card(d,(1710,690,2115,880),"AuditLogger",["acción · actor","IP · navegador"],LOGIC,PALE_BLUE,22,18)
    arrow(d,[(300,605),(385,605)],"1. selecciona",LOGIC,3,(305,565))
    arrow(d,[(760,550),(790,430)],"2. envía POST",LOGIC,3,(715,470))
    arrow(d,[(1190,335),(1260,335)],"3. autoriza",DEPLOY,3,(1185,295))
    arrow(d,[(1460,430),(1460,690)],"4. delega",LOGIC,3,(1475,535))
    arrow(d,[(1260,785),(1190,785)],"5. asigna lotes",DEPLOY,3,(1130,735))
    arrow(d,[(790,830),(690,950)],"6. bloquea y descuenta",DEPLOY,3,(650,865))
    arrow(d,[(1260,845),(760,1040)],"7. guarda entrega",SCENARIO,3,(875,960))
    arrow(d,[(1660,800),(1710,800)],"8. audita",LOGIC,3,(1640,750))
    arrow(d,[(1710,845),(1685,920),(690,920),(690,1140)],"9. persiste auditoría",LOGIC,3,(1080,895))
    arrow(d,[(1260,710),(1120,590),(760,590)],"10. devuelve comprobante",SCENARIO,3,(880,545))
    d.text((1100,1180),"FEFO, stock, detalle de entrega y auditoría participan en el mismo recorrido transaccional.",font=font(19,"semi"),fill=MUTED,anchor="mm")
    save(im,"01_vista_logica/02_diagrama_de_comunicacion.png")

def sequence():
    im,d=base("Diagrama de secuencia · dispensación","Vista lógica · 3 de 3","Secuencia temporal desde la selección del paciente hasta el comprobante.",LOGIC,2400,1450)
    parts=[("Personal",150,SCENARIO),("Navegador",450,LOGIC),("Middleware",750,DEPLOY),("Controller",1050,LOGIC),("StoreAction",1350,SCENARIO),("FEFO",1650,DEPLOY),("MySQL",1950,DEPLOY),("AuditLogger",2250,LOGIC)]
    top,bottom=230,1320
    for label,x,color in parts:
        rounded(d,(x-112,top-15,x+112,top+66),fill=WHITE,outline=color,radius=4,width=3)
        d.text((x,top+25),label,font=font(19,"bold"),fill=INK,anchor="mm")
        # La línea de vida UML es discontinua y no lleva punta de flecha.
        yy=top+66
        while yy<bottom:
            d.line((x,yy,x,min(yy+12,bottom)),fill="#8FA4AC",width=2)
            yy += 23
    # Rectángulos de activación sobre cada participante que procesa mensajes.
    activations={
        0:[(340,430),(1170,1220)],
        1:[(355,455),(1200,1265)],
        2:[(455,535)],
        3:[(535,650),(1250,1300)],
        4:[(650,1140)],
        5:[(735,900)],
        6:[(590,755),(900,1035),(1055,1105)],
        7:[(965,1050)],
    }
    for idx,ranges in activations.items():
        x=parts[idx][1]
        for y1,y2 in ranges:
            d.rectangle((x-8,y1,x+8,y2),fill="#8DCBD0",outline="#438C94",width=2)
    messages=[
        (350,0,1,"Selecciona paciente y productos"),
        (440,1,2,"Envía la solicitud de dispensación"),
        (530,2,3,"Verifica sesión, permiso y sede activa"),
        (620,3,4,"Entrega los datos validados"),
        (710,4,6,"Inicia transacción y bloquea registros"),
        (800,4,5,"Solicita cantidades de cada producto"),
        (890,5,6,"Consulta lotes vigentes ordenados por vencimiento"),
        (980,6,5,"Devuelve lotes y cantidades asignadas"),
        (1070,4,6,"Guarda entrega, detalle y existencias actualizadas"),
        (1160,4,7,"Registra actor, acción, IP y navegador"),
        (1250,3,1,"Devuelve el comprobante para mostrarlo"),
    ]
    for num,(y,a,b,label) in enumerate(messages,1):
        x1,x2=parts[a][1],parts[b][1]
        start=(x1+8,y) if x1<x2 else (x1-8,y)
        end=(x2-8,y) if x1<x2 else (x2+8,y)
        color=SCENARIO if a==0 else (DEPLOY if b in (5,6) else LOGIC)
        arrow(d,[start,end],color=color,width=3)
        mid=(start[0]+end[0])/2
        maxw=max(230,abs(end[0]-start[0])-30)
        wrapped(d,f"{num}. {label}",mid-maxw/2,y-37,maxw,font(14,"semi"),fill=INK,spacing=1,centered=True)
    arrow(d,[(1050,1310),(450,1310)],color=SCENARIO,width=3,dashed=True)
    wrapped(d,"12. Presenta el comprobante en pantalla",570,1270,370,font(15,"semi"),fill=INK,spacing=2,centered=True)
    d.text((1200,1370),"Recorrido exitoso con receta vigente y stock suficiente.",font=font(18),fill=MUTED,anchor="mm")
    save(im,"01_vista_logica/03_diagrama_de_secuencia.png")

def components():
    im,d=base("Diagrama de componentes","Vista de despliegue · 1 de 3","Componentes UML, puertos e interfaces de la aplicación Laravel.",DEPLOY,2200,1320)
    rounded(d,(500,190,1705,1115),fill="#FBFDFE",outline="#C77C7C",radius=10,width=3)
    d.text((535,205),"Aplicación web · PHP 8.5 · Laravel 13",font=font(25,"bold"),fill=DEPLOY)
    component_box(d,(70,380,405,590),"Navegador","Blade · JavaScript · CSS",LOGIC)
    component_box(d,(590,290,975,485),"Routes + middleware","web / API v1 · auth · permisos · sede",DEPLOY)
    component_box(d,(1200,290,1605,485),"Controllers + Requests","recepción y validación HTTP",DEPLOY)
    component_box(d,(1200,650,1605,845),"Actions + Services","dispensación · FEFO · recetas · auditoría",SCENARIO)
    component_box(d,(590,650,975,845),"Models + Query Builder","Eloquent · consultas · transacciones",LOGIC)
    component_box(d,(590,950,975,1100),"Views + recursos Vite","HTML imprimible · CSV · CSS / JS",PROCESS)
    component_box(d,(1775,535,2120,780),"MySQL / InnoDB","pacientes · recetas · entregas · lotes · stock",DEPLOY)
    # Flujo entre componentes y dependencias UML con flecha discontinua.
    arrow(d,[(405,485),(590,385)],"HTTPS",LOGIC,4,(440,405))
    arrow(d,[(975,385),(1200,385)],"«use»",DEPLOY,3,(1040,345),dashed=True)
    arrow(d,[(1402,485),(1402,650)],"«use»",DEPLOY,3,(1415,540),dashed=True)
    arrow(d,[(1200,745),(975,745)],"«access»",LOGIC,3,(1015,705),dashed=True)
    arrow(d,[(1605,745),(1775,650)],"SQL",DEPLOY,4,(1620,690))
    arrow(d,[(1200,810),(1070,890),(780,890),(780,950)],"renderiza vista",PROCESS,3,(900,860),dashed=True)
    arrow(d,[(590,1025),(475,1025),(475,590),(405,545)],"HTML / descarga CSV",PROCESS,3,(410,945),dashed=True)
    # Interfaz proporcionada por persistencia para los servicios.
    d.line((1755,650,1720,650),fill=DEPLOY,width=3)
    d.ellipse((1690,633,1724,667),fill=WHITE,outline=DEPLOY,width=3)
    d.text((1707,610),"IRepositorio",font=font(13,"semi"),fill=MUTED,anchor="mm")
    d.text((1100,1170),"La aplicación sirve los recursos web compilados por Vite desde public/build.",font=font(18,"semi"),fill=MUTED,anchor="mm")
    save(im,"02_vista_despliegue/01_diagrama_de_componentes.png")

def packages():
    im,d=base("Diagrama de paquetes","Vista de despliegue · 2 de 3","Paquetes UML con dependencias «use» entre directorios reales del repositorio.",DEPLOY,2200,1320)
    package(d,75,350,410,295,"routes/",["web.php · auth.php","Patients/ · Prescriptions/","Dispensations/ · Inventory/","Reports/ · Supplies/"],DEPLOY,PALE_RED,17)
    package(d,585,350,430,295,"app/Http/",["Controllers/","Requests/","Middleware/","entrada HTTP y autorización"],LOGIC,PALE_BLUE,18)
    package(d,1115,350,410,295,"app/Actions/",["casos de uso","transacciones","escrituras coordinadas"],SCENARIO,PALE_ORANGE,18)
    package(d,1625,350,500,295,"app/Services/ + Support/",["FEFO · auditoría","SedeContext · permisos","acceso a registros firmados"],PROCESS,PALE_GREEN,18)
    package(d,385,825,535,300,"resources/",["views/ · plantillas Blade","js/ · css/ · recursos Vite","pantallas HTML y reportes CSV"],PROCESS,PALE_GREEN,18)
    package(d,1200,825,600,300,"app/Models/ + database/",["Modelos Eloquent","migrations/ · seeders/","esquema y acceso a MySQL"],LOGIC,PALE_BLUE,18)
    arrow(d,[(485,485),(585,485)],"«use»",DEPLOY,3,(490,445),dashed=True)
    arrow(d,[(1015,485),(1115,485)],"«use»",LOGIC,3,(1010,445),dashed=True)
    arrow(d,[(1525,485),(1625,485)],"«use»",SCENARIO,3,(1525,445),dashed=True)
    arrow(d,[(1875,645),(1875,735),(1660,735),(1660,825)],"«access»",PROCESS,3,(1690,695),dashed=True)
    arrow(d,[(800,645),(800,825)],"«use»",LOGIC,3,(815,720),dashed=True)
    arrow(d,[(1525,645),(1590,645),(1590,825)],"«use»",SCENARIO,3,(1580,720),dashed=True)
    d.text((1100,1200),"Cada paquete agrupa archivos por responsabilidad; las flechas muestran dependencia del código.",font=font(18,"semi"),fill=MUTED,anchor="mm")
    save(im,"02_vista_despliegue/02_diagrama_de_paquetes.png")

def software_modules():
    im,d=base("Diagrama de módulos y dependencias","Vista de despliegue · 3 de 3","Paneles habilitados por rol y servicios compartidos de Farmacia Asistencial.",DEPLOY,2200,1320)
    def module(rect,title,body):
        x1,y1,x2,y2=rect
        # Las caras superior y derecha evocan los módulos tridimensionales del ejemplo.
        d.polygon([(x1,y1+20),(x1+22,y1),(x2-16,y1),(x2,y1+18),(x2,y2-18),(x2-18,y2),(x1,y2)],fill="#FFF8F3",outline="#D9951E")
        d.rectangle((x1,y1+20,x2-18,y2),fill="#FFF8F3",outline="#D9951E",width=3)
        d.text(((x1+x2)//2-8,y1+49),title,font=font(21,"bold"),fill=INK,anchor="mm")
        wrapped(d,body,x1+20,y1+78,x2-x1-52,font(16),fill=MUTED,spacing=3,centered=True)
    module((55,475,395,700),"Inicio de sesión","verifica credenciales y abre el contexto autorizado")
    module((515,240,965,420),"Panel de Gerencia","gestión institucional y auditoría de sedes")
    module((515,540,965,720),"Panel de Administrador de sede","usuarios, permisos y operación local")
    module((515,840,965,1020),"Panel de personal de farmacia","módulos visibles según permisos asignados")
    # Capacidades compartidas presentadas como componentes UML.
    component_box(d,(1320,190,2070,360),"Gestión de sedes, cuentas y roles","usuarios · asignaciones · permisos",LOGIC)
    component_box(d,(1320,405,2070,575),"Atención y prescripción","pacientes · ingresos · recetas · tratamientos",PROCESS)
    component_box(d,(1320,620,2070,790),"Dispensación y FEFO","entregas · lotes elegibles · comprobantes",SCENARIO)
    component_box(d,(1320,835,2070,1005),"Inventario y abastecimiento","existencias · ubicaciones · remesas",DEPLOY)
    component_box(d,(1320,1050,2070,1220),"Trazabilidad y reportes","auditoría · alertas · exportaciones",LOGIC)
    # El inicio de sesión conduce al panel que corresponda a la cuenta autenticada.
    d.line((395,588,455,588),fill=DEPLOY,width=3)
    d.line((455,330,455,930),fill=DEPLOY,width=3)
    for yy in (330,630,930):
        arrow(d,[(455,yy),(515,yy)],color=DEPLOY,width=3)
    # Los paneles se conectan primero con la autorización, que habilita los módulos según permisos.
    d.line((1005,330,1005,930),fill="#8097A0",width=3)
    for yy in (330,630,930):
        arrow(d,[(965,yy),(1005,yy)],color="#8097A0",width=2,dashed=True)
    module((1040,535,1280,735),"Permisos y rutas","valida el acceso y muestra los módulos permitidos")
    arrow(d,[(1005,630),(1040,630)],"«use»",color="#8097A0",width=2,label_xy=(1005,595),dashed=True)
    # La capa autorizada distribuye las solicitudes hacia los componentes de negocio.
    d.line((1300,275,1300,1135),fill="#8097A0",width=3)
    arrow(d,[(1280,630),(1300,630)],"«use»",color="#8097A0",width=2,label_xy=(1273,595),dashed=True)
    for yy in (275,490,705,920,1135):
        arrow(d,[(1300,yy),(1320,yy)],color="#8097A0",width=2,dashed=True)
    rounded(d,(65,1115,965,1225),fill=WHITE,outline="#D3E0E4",radius=15,width=2)
    wrapped(d,"La navegación muestra acciones según el rol y sus permisos efectivos. Gerencia puede operar módulos locales al ingresar en modo Auditor.",90,1138,850,font(17),fill=MUTED,spacing=5)
    save(im,"02_vista_despliegue/03_diagrama_de_modulos_y_dependencias.png")

def activity():
    im,d=base("Diagrama de actividad · dispensación","Vista de procesos","Actividad UML con carriles de responsabilidad y recorrido exitoso de una sola ruta.",PROCESS,2500,1510)
    top,bottom=205,1415
    lanes=[(65,850,"Personal de farmacia",PALE_ORANGE,SCENARIO),(850,1650,"Aplicación Laravel",PALE_GREEN,PROCESS),(1650,2435,"Base de datos MySQL",PALE_BLUE,LOGIC)]
    for x1,x2,label,fill,accent in lanes:
        d.rectangle((x1,top,x2,bottom),fill=fill,outline="#AABCC3",width=2)
        d.rectangle((x1,top,x2,top+62),fill=accent)
        d.text(((x1+x2)//2,top+31),label,font=font(22,"bold"),fill=WHITE,anchor="mm")
    # Inicio UML.
    d.ellipse((425,290,469,334),fill="#263A40",outline="#263A40")
    def action(rect,text):
        rounded(d,rect,fill=WHITE,outline=PROCESS,radius=24,width=4)
        wrapped(d,text,rect[0]+18,rect[1]+18,rect[2]-rect[0]-36,font(20,"semi"),fill=INK,spacing=4,centered=True)
    action((260,370,635,470),"Seleccionar paciente y sede operativa")
    arrow(d,[(447,334),(447,370)],color="#344A52",width=3)
    action((260,545,635,645),"Revisar receta, productos y cantidades pendientes")
    arrow(d,[(447,470),(447,545)],color="#344A52",width=3)
    action((260,720,635,820),"Confirmar la solicitud de dispensación")
    arrow(d,[(447,645),(447,720)],color="#344A52",width=3)
    action((1055,720,1445,820),"Validar permiso, sede y receta vigente")
    arrow(d,[(635,770),(1055,770)],color="#344A52",width=3)
    action((1055,895,1445,995),"Asignar los lotes disponibles por FEFO")
    arrow(d,[(1250,820),(1250,895)],color="#344A52",width=3)
    action((1845,895,2240,995),"Guardar entrega y detalle con los lotes asignados")
    arrow(d,[(1445,945),(1845,945)],color="#344A52",width=3)
    action((1845,1080,2240,1180),"Actualizar existencias y registrar movimiento y auditoría")
    arrow(d,[(2042,995),(2042,1080)],color="#344A52",width=3)
    action((1055,1195,1445,1295),"Mostrar el comprobante y las etiquetas")
    arrow(d,[(1845,1130),(1565,1130),(1565,1245),(1445,1245)],color="#344A52",width=3)
    # Nodo final UML.
    d.ellipse((1228,1342,1272,1386),fill=WHITE,outline="#263A40",width=4)
    d.ellipse((1237,1351,1263,1377),fill="#263A40",outline="#263A40")
    arrow(d,[(1250,1295),(1250,1342)],color="#344A52",width=3)
    save(im,"03_vista_procesos/01_diagrama_de_actividad.png")

def topology():
    im,d=base("Topología del sistema","Vista física · 1 de 2","Distribución de referencia en AWS: acceso web, aplicación Laravel y base de datos MySQL privada.",PHYSICAL,2200,1320)
    card(d,(70,440,390,710),"Dispositivos",["computador","tablet o teléfono","navegador web"],LOGIC,PALE_BLUE,24,20)
    card(d,(535,420,930,740),"Entrada web",["HTTPS","balanceador / proxy AWS","encabezados de proxy confiables"],PHYSICAL,PALE_PURPLE,25,19)
    card(d,(1080,330,1620,850),"Servidor de aplicación",["PHP 8.5 · Laravel 13","rutas web y API v1","Blade · JavaScript · CSS","recursos Vite en public/build","sesiones y logs de Laravel"],PHYSICAL,PALE_PURPLE,26,20)
    card(d,(1765,420,2125,740),"Amazon RDS",["MySQL / InnoDB","red privada","esquema de farmacia"],DEPLOY,PALE_RED,24,20)
    arrow(d,[(390,575),(535,575)],"HTTPS",PHYSICAL,5,(415,535))
    arrow(d,[(930,575),(1080,575)],"HTTP interno",PHYSICAL,5,(945,535))
    arrow(d,[(1620,575),(1765,575)],"MySQL · conexión privada",DEPLOY,5,(1605,535))
    rounded(d,(425,940,1785,1065),fill=WHITE,outline="#C9D5E0",radius=18,width=2)
    wrapped(d,"El catálogo es institucional; los movimientos de inventario y las operaciones clínicas se consultan dentro de la sede activa.",465,975,1280,font(20),fill=INK,spacing=6,centered=True)
    d.text((1100,1150),"La topología AWS representa el despliegue reportado; confirme runtime, balanceador y redes con la cuenta activa.",font=font(17),fill=MUTED,anchor="mm")
    save(im,"04_vista_fisica/01_topologia_del_sistema.png")

def deployment():
    im,d=base("Diagrama UML de despliegue","Vista física · 2 de 2","Nodos de ejecución, artefactos desplegados y canales de comunicación.",PHYSICAL,2200,1320)
    rounded(d,(75,320,500,900),fill="#FBFDFE",outline=LOGIC,radius=25,width=4)
    d.text((110,345),"«device»",font=font(20,"semi"),fill=LOGIC)
    d.text((110,382),"Equipo usuario",font=font(27,"bold"),fill=INK)
    card(d,(115,475,460,750),"«artifact»",["Navegador web","HTML de Blade","JavaScript y CSS"],LOGIC,PALE_BLUE,21,19)
    rounded(d,(650,240,1455,1000),fill="#FBFDFE",outline=PHYSICAL,radius=25,width=4)
    d.text((690,265),"«node»  Servidor de aplicación",font=font(27,"bold"),fill=PHYSICAL)
    d.text((690,305),"PHP 8.5 · Laravel 13",font=font(20),fill=MUTED)
    card(d,(705,375,1395,590),"«artifact» Aplicación",["public/index.php · routes/","app/Http · app/Actions · app/Services","app/Models · app/Support"],PHYSICAL,PALE_PURPLE,23,19)
    card(d,(705,655,1395,850),"«artifact» Recursos web",["resources/views","public/build/app.js","public/build/app.css"],PROCESS,PALE_GREEN,23,19)
    rounded(d,(1590,320,2125,900),fill="#FBFDFE",outline=DEPLOY,radius=25,width=4)
    d.text((1630,345),"«node»",font=font(20,"semi"),fill=DEPLOY)
    d.text((1630,382),"Amazon RDS",font=font(27,"bold"),fill=INK)
    card(d,(1645,475,2070,750),"«database» MySQL",["motor InnoDB","tablas y migraciones","pacientes · recetas","entregas · lotes · auditoría"],DEPLOY,PALE_RED,22,19)
    arrow(d,[(500,600),(650,600)],"HTTPS",PHYSICAL,5,(525,560))
    arrow(d,[(1455,600),(1590,600)],"TCP / MySQL privado",DEPLOY,5,(1425,560))
    d.text((1100,1090),"Las migraciones definen el esquema; Laravel atiende las pantallas y ejecuta las reglas del sistema.",font=font(19,"semi"),fill=MUTED,anchor="mm")
    save(im,"04_vista_fisica/02_diagrama_de_despliegue.png")

def use_case(filename,profile,subtitle,cases,note):
    im,d=base("Diagrama de casos de uso · "+profile,"Vista de escenarios (+1)",subtitle,SCENARIO,2200,1320)
    rounded(d,(520,220,2070,1090),fill="#FBFDFE",outline=SCENARIO,radius=26,width=4)
    d.text((560,237),"Sistema de Farmacia Asistencial",font=font(24,"bold"),fill=SCENARIO)
    stick_actor(d,265,655,profile,SCENARIO)
    slot=730/len(cases)
    centers=[300+int(slot*i+slot*.5) for i in range(len(cases))]
    for y in centers: d.line((316,633,610,y),fill="#90A5AD",width=3)
    for y,(name,description) in zip(centers,cases):
        d.ellipse((610,y-49,1980,y+49),fill=PALE_ORANGE,outline=SCENARIO,width=3)
        d.text((1295,y-24),name,font=font(23,"bold"),fill=INK,anchor="mm")
        d.text((1295,y+13),description,font=font(17),fill=MUTED,anchor="mm")
    rounded(d,(555,1120,2050,1195),fill=WHITE,outline="#D1DEE3",radius=16,width=2)
    wrapped(d,note,580,1138,1440,font(18),fill=MUTED,spacing=5)
    save(im,"05_vista_escenarios/"+filename)

def usecases():
    use_case("01_casos_de_uso_gerencia.png","Gerencia","Supervisión institucional y gestión de la red de sedes.",[
        ("Administrar sedes","crear, editar y consultar sedes"),
        ("Administrar cuentas y roles","crear usuarios y configurar permisos"),
        ("Asignar profesionales a sedes","mantener su adscripción institucional"),
        ("Consultar información institucional","reportes e inventario consolidado"),
        ("Ingresar a una sede en modo Auditor","habilita operaciones locales según permisos de sede"),
    ],"Las funciones clínicas locales quedan disponibles para Gerencia cuando ingresa al modo Auditor de una sede.")
    use_case("02_casos_de_uso_administrador_sede.png","Administrador de sede","Administración y operación integral dentro de su sede.",[
        ("Administrar usuarios y permisos","cuentas, roles y permisos locales"),
        ("Mantener edificios y boxes","infraestructura de la sede"),
        ("Registrar pacientes e ingresos","ficha institucional y atención local"),
        ("Gestionar recetas y tratamientos","prescripción y seguimiento farmacológico"),
        ("Registrar dispensaciones","validar receta y disponibilidad de stock"),
        ("Gestionar inventario y abastecimiento","lotes, ubicaciones, remesas y ajustes"),
        ("Consultar reportes y alertas","operación y trazabilidad de la sede"),
    ],"Los permisos efectivos se limitan al contexto de la sede asignada.")
    use_case("03_casos_de_uso_quimico_farmaceutico.png","Químico Farmacéutico","Supervisión farmacéutica, recetas y productos sujetos a control.",[
        ("Crear recetas y planes de tratamiento","registrar indicaciones farmacológicas"),
        ("Registrar dispensación","confirmar entrega de medicamentos"),
        ("Autorizar medicamento controlado","credenciales del QF durante la dispensación"),
        ("Administrar libro de controlados","registrar y conciliar movimientos"),
        ("Gestionar inventario y abastecimiento","existencias, lotes y solicitudes"),
        ("Administrar programas de salud","mantener programas y afiliaciones"),
    ],"La autorización de controlados queda asociada al usuario responsable y a la entrega.")
    use_case("04_casos_de_uso_tecnico_farmaceutico.png","Técnico Farmacéutico","Operaciones de farmacia, inventario y preparación de tratamientos.",[
        ("Crear receta","registrar indicaciones permitidas por su rol"),
        ("Registrar dispensación","entregar según receta y disponibilidad FEFO"),
        ("Preparar unidosis y carros","registrar preparación o salida"),
        ("Consultar y mover existencias","realizar traspasos y solicitudes de ajuste"),
        ("Registrar recepción","incorporar lotes recibidos según autorización"),
        ("Administrar personas autorizadas","registrar quién puede retirar medicamentos"),
    ],"Se muestran los permisos predeterminados del perfil; Gerencia y Administración de sede pueden tener permisos adicionales.")

def readme():
    lines=[
        "# Diagramas 4+1 · Farmacia Asistencial CESFAM","",
        "Cada vista y cada tipo de diagrama se entrega como PNG separado.","",
        "## Archivos","",
        "- 00_mapa_4mas1.png: mapa general de las vistas.",
        "- 01_vista_logica/: clases, comunicación y secuencia.",
        "- 02_vista_despliegue/: componentes, paquetes, módulos funcionales y dependencias del software.",
        "- 03_vista_procesos/: actividad de dispensación en una ruta lineal.",
        "- 04_vista_fisica/: topología AWS de referencia y UML de despliegue.",
        "- 05_vista_escenarios/: casos de uso para Gerencia, Administrador de sede, Químico Farmacéutico y Técnico Farmacéutico.","",
        "## Alcance","",
        "Los paquetes y reglas se contrastaron con rutas, controladores, acciones, servicios, middleware, modelos, migraciones y config/permissions.php.",
        "La actividad representa el recorrido exitoso de una dispensación con receta vigente y stock disponible.",
        "La topología muestra el despliegue AWS reportado y MySQL/InnoDB; confirmar runtime, balanceador y redes con el entorno activo.",
        "Los casos de uso resumen permisos predeterminados; los permisos pueden configurarse por rol y sede.",
    ]
    (OUT/"README.md").write_text("\n".join(lines)+"\n",encoding="utf-8")

def main():
    overview(); classes(); communication(); sequence(); components(); packages(); software_modules(); activity(); topology(); deployment(); usecases(); readme()
    print("Directorio:",OUT)
    print("PNG:",len(list(OUT.rglob("*.png"))))

if __name__=="__main__": main()
